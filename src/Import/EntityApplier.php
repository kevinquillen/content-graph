<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Language\LanguageInterface;

/**
 * Default entity applier for promotion package imports.
 *
 * For Create: instantiates a new entity of the packaged type and saves
 * with the payload's field values, the packaged UUID preserved, and a
 * resolved local ID assigned by Drupal.
 *
 * For CreateRevision: loads the existing target, updates its field
 * values from the payload, marks a new revision (if the entity type is
 * revisionable), and saves. The previous default revision becomes a
 * historical revision; the freshly saved one becomes default.
 *
 * For SkipIdentical: no-op success. The orchestrator still calls us so
 * audit log writes happen consistently.
 *
 * Reference fields are resolved at apply time via the EntityMatcher:
 * each packaged target_uuid is looked up on the target, and the field
 * item is rewritten to use the local target_id. References that cannot
 * be resolved (target absent on this site, not in this package) are
 * dropped with a warning so a partial import does not corrupt the
 * referencing entity's field — Drupal would otherwise reject the save
 * or store a dangling id.
 *
 * V1 limitation: file entities are saved with the packaged uri as-is.
 * Asset byte transfer is not implemented yet; the target's filesystem
 * must already contain the file at the packaged uri, or the File entity
 * will reference missing bytes. Recorded as a known gap; full asset
 * transfer is a follow-up commit.
 */
final readonly class EntityApplier implements EntityApplierInterface {

  /**
   * Reference-shaped field types whose items carry packaged UUIDs.
   *
   * Must stay in sync with ContentEntitySerializer::REFERENCE_FIELD_TYPES;
   * the serializer emits these as target_uuid, the applier resolves them
   * back to target_id.
   */
  private const REFERENCE_FIELD_TYPES = [
    'entity_reference',
    'entity_reference_revisions',
    'file',
    'image',
  ];

  /**
   * Fields the applier drops from incoming payloads, keyed by entity type.
   *
   * Security boundary, not a convenience filter. These fields represent
   * authorization state that must NEVER change through a content push:
   *
   * - `user.roles`: role assignments are an authorization concern, not a
   *   content concern. Content_graph deliberately does not map them
   *   across environments. New users land with just `authenticated`
   *   (plus the user_stub `status=0` block). Existing users keep
   *   whatever roles the target admin granted them. The package can
   *   carry roles for audit visibility; the applier discards them at
   *   the boundary.
   *
   * Add fields here only when their cross-environment transfer would
   * constitute a privilege escalation vector. Content-shaped fields
   * (mail, timezone, preferred_langcode) DO round-trip — they're
   * identity data, not authorization data.
   */
  private const STRIPPED_FIELDS_BY_ENTITY_TYPE = [
    'user' => ['roles'],
  ];

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private EntityMatcherInterface $matcher,
    private FieldRehydratorRegistry $rehydrators,
    private TrashStateApplier $trashState,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function apply(ImportPlanItem $item, array $payload, ?EntityInterface $existing): EntityApplierResult {
    if ($item->status === PlanItemStatus::SkipIdentical) {
      return EntityApplierResult::success($existing?->id() === NULL ? NULL : (string) $existing->id());
    }
    if ($item->status !== PlanItemStatus::Create && $item->status !== PlanItemStatus::CreateRevision) {
      return EntityApplierResult::failure(sprintf(
        'EntityApplier refuses to apply status %s for %s:%s.',
        $item->status->value,
        $item->entityType,
        $item->uuid,
      ));
    }

    if (!$this->entityTypeManager->hasDefinition($item->entityType)) {
      return EntityApplierResult::failure(sprintf('Unknown entity type %s.', $item->entityType));
    }

    try {
      if ($item->status === PlanItemStatus::Create) {
        return $this->applyCreate($item, $payload);
      }
      return $this->applyRevision($item, $payload, $existing);
    }
    catch (\Throwable $e) {
      return EntityApplierResult::failure(sprintf(
        'Apply failed for %s:%s: %s',
        $item->entityType,
        $item->uuid,
        $e->getMessage(),
      ));
    }
  }

  /**
   * Creates a brand-new entity from the packaged payload.
   *
   * Race defense for concurrent workers: if another worker created
   * an entity with the same UUID between this job's planning and
   * apply (both planned as `create` based on a snapshot of target
   * state, the other won), the unique-key insert raises
   * IntegrityConstraintViolationException. We catch it, re-load the
   * winner's entity, and return success — the alternative is a
   * confusing duplicate-key failure surfaced to the operator.
   *
   * Assumption baked into the recovery: two concurrent applies of
   * the same UUID carry the same content (same source state). This
   * holds for the common case of "two editors triggering Send to
   * Staging at the same time on different pages that share a
   * dependency." If a future scenario can produce different content
   * for the same UUID concurrently, this would silently take the
   * winner's version; an operator warning lets that surface in the
   * report rather than being invisible.
   */
  private function applyCreate(ImportPlanItem $item, array $payload): EntityApplierResult {
    $warnings = [];
    $storage = $this->entityTypeManager->getStorage($item->entityType);
    $values = $this->initialEntityValues($payload, $warnings);
    $entity = $storage->create($values);
    $this->applyRevisionMetadata($entity, $payload);
    if ($entity instanceof ContentEntityInterface) {
      $this->applyTranslations($entity, $payload, $warnings);
    }
    try {
      // A create can also land trashed, when the source deleted something
      // this target never had. Passing wasTrashed = FALSE is not a
      // simplification: a target that does not hold the entity cannot hold
      // it trashed, so this is always the live-to-trashed transition and
      // Trash's handlers run, which among other things stops Pathauto
      // generating an alias for content that arrives already deleted.
      $warnings = array_merge(
        $warnings,
        $this->trashState->saveWithTrashState($entity, $payload, FALSE, static fn () => $entity->save()),
      );
    }
    catch (\Throwable $e) {
      // Race defense: Drupal wraps the underlying DB constraint
      // violation in EntityStorageException, so we can't reliably
      // catch by IntegrityConstraintViolationException — different
      // entity types/storages wrap differently. Instead: any save
      // failure prompts a "did another worker create this uuid?"
      // check via the matcher. If yes, race detected; if no, the
      // failure was unrelated and we re-throw to the outer handler.
      $existingByUuid = $this->matcher->match($item->entityType, $item->uuid);
      if ($existingByUuid === NULL) {
        throw $e;
      }
      $warnings[] = sprintf(
        'Concurrent-apply race detected for %s:%s — another worker created this entity first; treating as success with the existing row (local id %s).',
        $item->entityType,
        $item->uuid,
        (string) $existingByUuid->id(),
      );
      return EntityApplierResult::success((string) $existingByUuid->id(), $warnings);
    }
    $this->applyAliases($entity, $payload, $warnings);
    return EntityApplierResult::success((string) $entity->id(), $warnings);
  }

  /**
   * Updates an existing entity and saves it as a new revision.
   */
  private function applyRevision(ImportPlanItem $item, array $payload, ?EntityInterface $existing): EntityApplierResult {
    if (!$existing instanceof ContentEntityInterface) {
      return EntityApplierResult::failure(sprintf(
        'CreateRevision requires an existing entity but none was provided for %s:%s.',
        $item->entityType,
        $item->uuid,
      ));
    }

    $warnings = [];

    // Before the field loop: applying the payload overwrites `deleted`, so
    // after it the field describes the source rather than the target.
    $wasTrashed = $this->trashState->isTrashed($existing);

    foreach ($this->fieldValuesFromPayload($payload, $warnings) as $fieldName => $value) {
      if (!$existing->hasField($fieldName)) {
        $warnings[] = sprintf('Skipped field %s: not present on target entity.', $fieldName);
        continue;
      }
      $existing->set($fieldName, $value);
    }

    $this->applyTranslations($existing, $payload, $warnings);

    // ContentEntityBase implements RevisionableInterface regardless
    // of whether the entity TYPE supports revisions, so the instanceof
    // check passes for User and other non-revisionable types — then
    // setNewRevision() throws \LogicException at the Drupal core
    // layer. Gate on the entity type's own isRevisionable() flag so
    // non-revisionable entities update in place cleanly.
    if ($existing instanceof RevisionableInterface && $existing->getEntityType()->isRevisionable()) {
      $existing->setNewRevision(TRUE);
      if ($existing instanceof RevisionLogInterface) {
        $log = (string) ($payload['revision_log'] ?? '');
        $existing->setRevisionLogMessage($log !== '' ? $log : 'Imported by content_graph');
        $existing->setRevisionCreationTime(time());
        $revisionUid = $this->resolveUserId($payload['revision_uid_uuid'] ?? NULL);
        if ($revisionUid !== NULL) {
          $existing->setRevisionUserId((int) $revisionUid);
        }
      }
    }

    $this->applyModerationState($existing, $payload);

    // The save goes through the trash applier rather than being called
    // directly: promoting a deletion means writing one more field, but
    // also running what Trash runs around a soft delete, and reading an
    // absent timestamp as a restore. On an entity type Trash does not
    // manage this is just $existing->save().
    $warnings = array_merge(
      $warnings,
      $this->trashState->saveWithTrashState($existing, $payload, $wasTrashed, static fn () => $existing->save()),
    );

    // After the trash state, not before: the default Trash handler removes
    // the aliases core would have removed on a hard delete, and a package
    // built from a trashed entity carries none to put back.
    $this->applyAliases($existing, $payload, $warnings);
    return EntityApplierResult::success((string) $existing->id(), $warnings);
  }

  /**
   * Recreates the entity's URL aliases against its local ID.
   *
   * The packaged rows carry only the alias text and language, because a
   * path_alias row's `path` embeds the source site's entity ID and would
   * point at the wrong node here, or at nothing. The path is rebuilt from
   * whatever ID this site assigned.
   *
   * Existing aliases for the same path and language are updated rather
   * than duplicated, so re-importing does not accumulate rows. Aliases
   * present here but absent from the package are left alone: the package
   * describes what the source has, not what this site may not have.
   *
   * Never fatal. An alias is navigational, and losing one is not worth
   * failing an import that has already written the content.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity that was just saved.
   * @param array $payload
   *   The packaged entity payload.
   * @param array $warnings
   *   Collected warnings, appended to in place.
   */
  private function applyAliases(EntityInterface $entity, array $payload, array &$warnings): void {
    $rows = $payload['aliases'] ?? [];
    if (!is_array($rows) || $rows === [] || !$this->entityTypeManager->hasDefinition('path_alias')) {
      return;
    }
    try {
      $internal = '/' . $entity->toUrl('canonical')->getInternalPath();
    }
    catch (\Throwable) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('path_alias');
    foreach ($rows as $row) {
      if (!is_array($row) || ($row['alias'] ?? '') === '') {
        continue;
      }
      $alias = (string) $row['alias'];
      $langcode = (string) ($row['langcode'] ?? LanguageInterface::LANGCODE_NOT_SPECIFIED);
      try {
        $existing = $storage->loadByProperties([
          'path' => $internal,
          'langcode' => $langcode,
        ]);
        $record = $existing ? reset($existing) : $storage->create([
          'path' => $internal,
          'langcode' => $langcode,
        ]);
        if ($record->getAlias() === $alias) {
          continue;
        }
        $record->setAlias($alias);
        $record->save();
      }
      catch (\Throwable $e) {
        $warnings[] = sprintf(
          'Could not apply alias %s for %s: %s',
          $alias,
          $internal,
          $e->getMessage(),
        );
      }
    }
  }

  /**
   * Adds or updates non-default translations from the payload.
   *
   * Drupal stores translatable field values per-language; non-translatable
   * fields are shared. The serializer emits only translatable fields in
   * each translation block, so we set them on the per-language translation
   * proxy. Subsequent ::save() persists all translations in one revision.
   *
   * Failure modes:
   * - Entity not translatable → all translation langcodes warned and skipped
   *   (target bundle has translation disabled even though the source bundle
   *   doesn't, common when content models drift between sites).
   * - Field present in packaged translation but missing on target → warned
   *   and skipped per field, other fields continue.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity receiving the translations.
   * @param array<string, mixed> $payload
   *   The serialized entity payload carrying translation blocks.
   * @param list<string> $warnings
   *   Mutable warning list appended to when a translation is skipped.
   */
  private function applyTranslations(ContentEntityInterface $entity, array $payload, array &$warnings): void {
    $translations = $payload['translations'] ?? [];
    if (!is_array($translations) || $translations === []) {
      return;
    }
    if (!$entity->isTranslatable()) {
      foreach (array_keys($translations) as $langcode) {
        $warnings[] = sprintf(
          'Translation "%s" skipped: entity type %s bundle %s does not support translation on target.',
          (string) $langcode,
          $entity->getEntityTypeId(),
          $entity->bundle(),
        );
      }
      return;
    }
    $entityType = $entity->getEntityTypeId();
    foreach ($translations as $langcode => $translationPayload) {
      if (!is_array($translationPayload) || !isset($translationPayload['fields']) || !is_array($translationPayload['fields'])) {
        continue;
      }
      $langcode = (string) $langcode;
      $translation = $entity->hasTranslation($langcode)
        ? $entity->getTranslation($langcode)
        : $entity->addTranslation($langcode);
      foreach ($this->fieldValuesFromFields($translationPayload['fields'], $entityType, $warnings) as $name => $value) {
        if (!$translation->hasField($name)) {
          $warnings[] = sprintf('Skipped field "%s" in "%s" translation: not present on target entity.', $name, $langcode);
          continue;
        }
        $translation->set($name, $value);
      }
    }
  }

  /**
   * Builds the initial values array for storage->create().
   *
   * Includes uuid, langcode, bundle, field values, and per-entity-type
   * adjustments such as forcing status=0 for user_stub payloads.
   *
   * @param array<string, mixed> $payload
   *   The serialized entity payload.
   * @param list<string> $warnings
   *   Mutable warning list.
   */
  private function initialEntityValues(array $payload, array &$warnings): array {
    $values = [
      'uuid' => (string) $payload['uuid'],
    ];
    if (!empty($payload['bundle'])) {
      $bundleKey = $this->bundleKey((string) $payload['entity_type']);
      if ($bundleKey !== NULL) {
        $values[$bundleKey] = $payload['bundle'];
      }
    }
    if (!empty($payload['langcode'])) {
      $values['langcode'] = $payload['langcode'];
    }
    foreach ($this->fieldValuesFromPayload($payload, $warnings) as $name => $value) {
      $values[$name] = $value;
    }

    // Drop the packaged revision ID and let this site allocate one.
    //
    // Revision IDs are a global auto-increment per entity type, not a
    // counter per entity, and they advance on every save of every entity —
    // so two environments diverge on them far faster than on entity IDs. A
    // target with more editing churn is routinely ahead, and inserting at
    // the packaged revision ID then hits a primary key belonging to some
    // unrelated entity's revision. Observed: a new node packaged with vid
    // 34641 against a target already at 34671, where that vid belonged to a
    // different node entirely.
    //
    // The entity ID is deliberately NOT dropped. Config references entities
    // by ID — Views filters especially — so preserving it is what keeps
    // those working across environments, and a collision there is rare
    // enough to be worth blocking on rather than silently renumbering.
    // Nothing references a revision ID that way; Paragraphs'
    // target_revision_id is the one exception, and its rehydrator resolves
    // that by uuid rather than by the packaged number.
    //
    // The update path already does this: applyRevision() calls
    // setNewRevision(TRUE), which core implements by setting the revision
    // key to NULL. This is the same thing for entities arriving for the
    // first time, and is why updates have always worked while creates
    // fataled.
    $revisionKey = $this->revisionKey((string) $payload['entity_type']);

    if ($revisionKey !== NULL) {
      unset($values[$revisionKey]);
    }

    // User stub lands blocked; admin activates manually after review.
    if (!empty($payload['user_stub'])) {
      $values['status'] = 0;
    }

    return $values;
  }

  /**
   * Converts the packaged `fields` map into a Drupal field-values array.
   *
   * Convenience wrapper that pulls `fields` and `entity_type` out of a
   * full payload. See ::fieldValuesFromFields() for the actual logic.
   *
   * @param array<string, mixed> $payload
   *   The serialized entity payload.
   * @param list<string> $warnings
   *   Mutable warning list.
   *
   * @return array<string, mixed>
   *   The Drupal field-values array keyed by field name.
   */
  private function fieldValuesFromPayload(array $payload, array &$warnings): array {
    return $this->fieldValuesFromFields(
      $payload['fields'] ?? [],
      (string) ($payload['entity_type'] ?? ''),
      $warnings,
    );
  }

  /**
   * Converts a packaged `fields` map into a Drupal field-values array.
   *
   * Reference field items are rewritten from target_uuid to target_id by
   * resolving against the live target site. Unresolvable references are
   * dropped with a warning. Used directly by ::applyTranslations() to
   * apply per-translation field overrides — a translation payload has
   * `fields` but not the surrounding `entity_type` key.
   *
   * @param array<string, mixed> $fields
   *   Packaged fields map ('field_name' => ['type' => …, 'values' => […]]).
   * @param string $entityType
   *   The owning entity type id; needed to skip the bundle key field.
   * @param list<string> $warnings
   *   Mutable warning list.
   *
   * @return array<string, mixed>
   *   The Drupal field-values array keyed by field name.
   */
  private function fieldValuesFromFields(array $fields, string $entityType, array &$warnings): array {
    $out = [];
    // The entity type's bundle field (e.g. `vid` on taxonomy_term) often
    // appears in the packaged fields map as an entity reference to a
    // Config entity. Initial entity values already set it from the
    // payload's structural `bundle` key, so skip it here to avoid
    // overwriting it with an unresolvable target_id.
    $bundleKey = $this->bundleKey($entityType);
    $strippedFields = array_flip(self::STRIPPED_FIELDS_BY_ENTITY_TYPE[$entityType] ?? []);
    foreach ($fields as $name => $field) {
      if ($bundleKey !== NULL && $name === $bundleKey) {
        continue;
      }
      // Security boundary: see STRIPPED_FIELDS_BY_ENTITY_TYPE docblock.
      // The package may carry these for audit visibility; the applier
      // discards them so content promotion never escalates privilege.
      if (isset($strippedFields[$name])) {
        $warnings[] = sprintf(
          'Field "%s" on %s entity discarded at apply boundary: changing it through a content push is not permitted; manage via the target admin UI instead.',
          $name,
          $entityType,
        );
        continue;
      }
      if (!is_array($field) || !isset($field['type'])) {
        continue;
      }
      $values = $field['values'] ?? [];
      if (!is_array($values) || $values === []) {
        // Redacted fields show up as 'values' => '***redacted***' (string).
        // Skip those — there is nothing meaningful to apply.
        continue;
      }
      // First-class extension point: if a rehydrator is registered for
      // this field type (layout_section, eventually paragraphs, etc.),
      // it converts the portable payload back to the native field
      // value. Falls through to the generic reference / scalar paths
      // below when no rehydrator claims the type.
      $rehydrator = $this->rehydrators->rehydratorFor((string) $field['type']);
      if ($rehydrator !== NULL) {
        $result = $rehydrator->rehydrate($name, $values);
        foreach ($result['warnings'] ?? [] as $w) {
          $warnings[] = sprintf('[%s] %s', $name, $w);
        }
        if (!empty($result['values'])) {
          $out[$name] = $result['values'];
        }
        continue;
      }
      if (in_array($field['type'], self::REFERENCE_FIELD_TYPES, TRUE)) {
        $resolved = [];
        foreach ($values as $item) {
          if (!is_array($item)) {
            continue;
          }
          $targetType = (string) ($item['target_entity_type'] ?? '');
          $targetUuid = (string) ($item['target_uuid'] ?? '');
          if ($targetType === '' || $targetUuid === '') {
            continue;
          }
          $target = $this->matcher->match($targetType, $targetUuid);
          if ($target === NULL) {
            $warnings[] = sprintf('Reference %s -> %s:%s could not be resolved on target.', $name, $targetType, $targetUuid);
            continue;
          }
          $resolved[] = ['target_id' => (int) $target->id()] + $this->stripReferenceItemMetadata($item);
        }
        if ($resolved !== []) {
          $out[$name] = $resolved;
        }
        continue;
      }
      $out[$name] = $values;
    }
    return $out;
  }

  /**
   * Drops keys from a reference item that the applier reconstructed.
   *
   * Leaves only descriptive sidecar values like alt/title/width/height on
   * image items; target identity keys are replaced by target_id.
   *
   * @return array<string, mixed>
   *   The reference item with reconstructed identity keys removed.
   */
  private function stripReferenceItemMetadata(array $item): array {
    unset($item['target_entity_type'], $item['target_uuid']);
    return $item;
  }

  /**
   * Sets created/changed timestamps on the new entity when packaged.
   */
  private function applyRevisionMetadata(EntityInterface $entity, array $payload): void {
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }
    if ($entity->hasField('created') && isset($payload['created']) && is_int($payload['created'])) {
      $entity->set('created', $payload['created']);
    }
    if ($entity->hasField('changed') && isset($payload['changed']) && is_int($payload['changed'])) {
      $entity->set('changed', $payload['changed']);
    }
    if ($entity instanceof RevisionLogInterface) {
      $log = (string) ($payload['revision_log'] ?? '');
      if ($log !== '') {
        $entity->setRevisionLogMessage($log);
      }
      $revisionUid = $this->resolveUserId($payload['revision_uid_uuid'] ?? NULL);
      if ($revisionUid !== NULL) {
        $entity->setRevisionUserId((int) $revisionUid);
      }
    }
    $this->applyModerationState($entity, $payload);
  }

  /**
   * Mirrors the source moderation state if the entity supports it.
   */
  private function applyModerationState(EntityInterface $entity, array $payload): void {
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }
    $state = $payload['moderation_state'] ?? NULL;
    if ($state === NULL || !$entity->hasField('moderation_state')) {
      return;
    }
    $entity->set('moderation_state', (string) $state);
  }

  /**
   * The revision key for an entity type, when it is revisionable.
   *
   * NULL for entity types without revisions, where there is nothing to drop
   * and the payload carries no revision field anyway.
   */
  private function revisionKey(string $entityType): ?string {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }

    $definition = $this->entityTypeManager->getDefinition($entityType);

    if (!$definition->isRevisionable()) {
      return NULL;
    }

    $key = $definition->getKey('revision');

    return is_string($key) && $key !== '' ? $key : NULL;
  }

  /**
   * Returns the field name used to store an entity type's bundle.
   *
   * Node → `type`, taxonomy_term → `vid`, media/paragraph → `bundle`,
   * single-bundle types → NULL.
   */
  private function bundleKey(string $entityType): ?string {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }
    $definition = $this->entityTypeManager->getDefinition($entityType);
    $key = $definition->getKey('bundle');
    return $key === FALSE || $key === '' ? NULL : $key;
  }

  /**
   * Resolves a packaged user UUID to a local user id.
   */
  private function resolveUserId(?string $uuid): ?string {
    if ($uuid === NULL || $uuid === '') {
      return NULL;
    }
    $user = $this->matcher->match('user', $uuid);
    return $user === NULL ? NULL : (string) $user->id();
  }

}
