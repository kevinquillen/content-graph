<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;

/**
 * Default serializer for content entities bound for a promotion package.
 *
 * Walks every non-computed field, converting reference values from local
 * integer IDs to portable target UUIDs. Sensitive field values are replaced
 * with the redactor's placeholder before being returned. Per-entity-type
 * deviation from this default is the job of provider plugins.
 *
 * For translatable entities each non-default translation is serialized into
 * the payload's `translations` map. Only fields marked translatable on the
 * bundle are emitted per translation — non-translatable fields are shared
 * across languages in Drupal's storage, so the default translation's top-
 * level `fields` carry their canonical values. The importer addTranslation()s
 * each non-default langcode and applies its translatable-field overrides.
 */
final readonly class ContentEntitySerializer implements ContentEntitySerializerInterface {

  public const SCHEMA = 'drupal-content-graph-entity-package/v1';

  /**
   * Reference-shaped field types whose items must be rewritten to UUIDs.
   */
  private const REFERENCE_FIELD_TYPES = [
    'entity_reference',
    'entity_reference_revisions',
    'file',
    'image',
  ];

  /**
   * Item-level keys dropped because they are local to the source site.
   *
   * `target_id` is replaced by `target_uuid`. `target_revision_id` is dropped
   * because revision IDs do not transfer; the importer will resolve the target
   * entity's latest default revision instead. `processed` is a computed
   * property the text field recalculates from value plus format on render.
   *
   * `format` is deliberately NOT stripped. It is stored data, not a computed
   * artifact, and nothing in the import path can reconstruct it from the
   * value. Dropping it wrote a NULL format on the target, which makes
   * check_markup() fall back to the fallback format (plain_text) and escape
   * the markup, so imported rich text rendered as visible HTML tags.
   */
  private const STRIPPED_ITEM_KEYS = [
    'target_id',
    'target_revision_id',
    'processed',
  ];

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private SensitiveFieldRedactor $redactor,
    private ?FieldTypeClassifier $classifier = NULL,
  ) {
  }

  /**
   * Collects the entity's URL aliases as portable rows.
   *
   * Aliases are carried as an attribute of the entity rather than as
   * entities in their own right. A path_alias row points at the entity
   * (`/node/6976`) rather than the reverse, so it never appears in the
   * entity's dependency closure and would otherwise never be packaged. The
   * result was a pushed node arriving with no pretty URL: /node/ID worked
   * and the alias 404'd.
   *
   * The stored `path` is per-site, since it embeds the local entity ID, so
   * only the alias text and language travel. The importer rebuilds the
   * path from whatever ID the entity has on that site.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity whose aliases to collect.
   *
   * @return list<array{alias: string, langcode: string}>
   *   Alias rows, ordered for a stable payload.
   */
  private function aliases(ContentEntityInterface $entity): array {
    if (!$this->entityTypeManager->hasDefinition('path_alias') || $entity->isNew()) {
      return [];
    }
    try {
      $internal = '/' . $entity->toUrl('canonical')->getInternalPath();
    }
    catch (\Throwable) {
      // No canonical route, so there is nothing an alias could point at.
      return [];
    }

    $rows = [];
    $aliases = $this->entityTypeManager->getStorage('path_alias')
      ->loadByProperties(['path' => $internal]);
    foreach ($aliases as $alias) {
      $rows[] = [
        'alias' => (string) $alias->getAlias(),
        'langcode' => (string) $alias->language()->getId(),
      ];
    }
    usort($rows, static fn (array $a, array $b): int => [$a['langcode'], $a['alias']] <=> [$b['langcode'], $b['alias']]);
    return $rows;
  }

  /**
   * {@inheritdoc}
   */
  public function serialize(ContentEntityInterface $entity): array {
    $warnings = [];
    $fields = $this->serializeEntityFields($entity, $warnings);
    ksort($fields);
    $translations = $this->serializeNonDefaultTranslations($entity, $warnings);

    return [
      'schema' => self::SCHEMA,
      'entity_type' => $entity->getEntityTypeId(),
      'bundle' => $entity->bundle(),
      'uuid' => (string) $entity->uuid(),
      'langcode' => $entity->language()->getId(),
      'revision_id' => $this->revisionId($entity),
      'revision_log' => $this->revisionLog($entity),
      'revision_uid_uuid' => $this->revisionUserUuid($entity),
      'moderation_state' => $this->moderationState($entity),
      'created' => $this->timestamp($entity, 'created'),
      'changed' => $this->timestamp($entity, 'changed'),
      'aliases' => $this->aliases($entity),
      'fields' => $fields,
      'translations' => $translations,
      'warnings' => $warnings,
    ];
  }

  /**
   * Serializes one entity (or one translation) into the `fields` map shape.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity or translation to serialize.
   * @param list<string> $warnings
   *   Mutable warning list passed through field-level serializers.
   * @param bool $translatableOnly
   *   When TRUE, only fields marked translatable on the bundle are emitted.
   *   Used by per-translation serialization to avoid duplicating shared
   *   field values across languages.
   *
   * @return array<string, array{type: string, values: mixed}>
   *   Field values keyed by field name, each with its type and values.
   */
  private function serializeEntityFields(ContentEntityInterface $entity, array &$warnings, bool $translatableOnly = FALSE): array {
    $fields = [];
    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if (!$entity->hasField($field_name) || $definition->isComputed()) {
        continue;
      }
      if ($translatableOnly && !$definition->isTranslatable()) {
        continue;
      }
      if ($this->redactor->isRedacted($field_name)) {
        $fields[$field_name] = [
          'type' => $definition->getType(),
          'values' => SensitiveFieldRedactor::PLACEHOLDER,
        ];
        continue;
      }
      $values = $this->serializeField($entity->get($field_name), $definition->getType(), $warnings);
      if ($values === []) {
        continue;
      }
      $fields[$field_name] = [
        'type' => $definition->getType(),
        'values' => $values,
      ];
    }
    return $fields;
  }

  /**
   * Builds the per-translation `translations` map for translatable entities.
   *
   * @return array<string, array{langcode: string, fields: array<string, mixed>, changed: int|null}>
   *   Map keyed by non-default langcode. Empty for untranslatable entities
   *   or when only the default translation exists.
   */
  private function serializeNonDefaultTranslations(ContentEntityInterface $entity, array &$warnings): array {
    if (!$entity->isTranslatable()) {
      return [];
    }
    $defaultLangcode = $entity->language()->getId();
    $translations = [];
    foreach ($entity->getTranslationLanguages() as $language) {
      $langcode = $language->getId();
      if ($langcode === $defaultLangcode) {
        continue;
      }
      $translation = $entity->getTranslation($langcode);
      if (!$translation instanceof ContentEntityInterface) {
        continue;
      }
      $fields = $this->serializeEntityFields($translation, $warnings, translatableOnly: TRUE);
      ksort($fields);
      $translations[$langcode] = [
        'langcode' => $langcode,
        'fields' => $fields,
        'changed' => $this->timestamp($translation, 'changed'),
      ];
    }
    ksort($translations);
    return $translations;
  }

  /**
   * Serializes one field's items into a list of value arrays.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $items
   *   The field item list to serialize.
   * @param string $field_type
   *   The field type plugin ID.
   * @param list<string> $warnings
   *   Mutable warning list passed through item-level serializers.
   *
   * @return list<mixed>
   *   The serialized field item values.
   */
  private function serializeField(FieldItemListInterface $items, string $field_type, array &$warnings): array {
    $output = [];
    $canonical = $this->canonicalReferenceType($field_type);
    foreach ($items as $item) {
      if ($canonical !== NULL) {
        // Pass the canonical type to keep the reference-shape logic
        // simple (target_id → target_uuid rewrite). The original
        // $field_type column is preserved on the edge row for diagnostics.
        $value = $this->serializeReferenceItem($item, $canonical, $warnings);
      }
      elseif ($field_type === 'link') {
        $value = $this->serializeLinkItem($item);
      }
      else {
        $value = $this->serializeScalarItem($item);
      }
      if ($value === NULL) {
        continue;
      }
      $output[] = $value;
    }
    return $output;
  }

  /**
   * Returns the canonical reference shape for a field type.
   *
   * Returns NULL when the field isn't reference-like. Prefers the
   * FieldTypeClassifier (catches custom types via class
   * inheritance — Site Studio's cohesion_entity_reference_revisions
   * is the motivating case) and falls back to the legacy hardcoded
   * list when the classifier isn't injected.
   */
  private function canonicalReferenceType(string $fieldType): ?string {
    if ($this->classifier !== NULL) {
      return $this->classifier->classify($fieldType);
    }
    return in_array($fieldType, self::REFERENCE_FIELD_TYPES, TRUE) ? $fieldType : NULL;
  }

  /**
   * Serializes a reference item, replacing target_id with target_uuid.
   *
   * Items whose target cannot be loaded still emit a stub with a NULL UUID
   * and a warning so import-side preflight can surface the dangling edge.
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The reference field item to serialize.
   * @param string $field_type
   *   The canonical reference field type.
   * @param list<string> $warnings
   *   Mutable warning list appended to when a target cannot load.
   */
  private function serializeReferenceItem(FieldItemInterface $item, string $field_type, array &$warnings): ?array {
    $value = $item->getValue();
    if (empty($value['target_id'])) {
      return NULL;
    }
    $target = $this->resolveTarget($item, $field_type);
    foreach (self::STRIPPED_ITEM_KEYS as $key) {
      unset($value[$key]);
    }
    $target_entity_type = $target?->getEntityTypeId() ?? $this->targetEntityTypeFromDefinition($item, $field_type);
    $target_uuid = $target?->uuid();
    if ($target_uuid === NULL) {
      $warnings[] = sprintf(
        'Reference field %s delta missing target entity (%s:%s)',
        $item->getFieldDefinition()->getName(),
        $target_entity_type ?? 'unknown',
        (string) ($item->target_id ?? 'unknown'),
      );
    }
    return [
      'target_entity_type' => $target_entity_type,
      'target_uuid' => $target_uuid,
    ] + $value;
  }

  /**
   * Serializes a link item, rewriting `entity:` URIs to UUID form.
   *
   * Output URIs use the form `entity:{type}/uuid:{uuid}` so the importer can
   * resolve the target without relying on a numeric local ID. Non-entity
   * URIs (http://, mailto:, internal:) pass through unchanged.
   */
  private function serializeLinkItem(FieldItemInterface $item): ?array {
    $value = $item->getValue();
    $uri = is_string($value['uri'] ?? NULL) ? $value['uri'] : '';
    if ($uri === '') {
      return NULL;
    }
    if (str_starts_with($uri, 'entity:')) {
      $rest = substr($uri, strlen('entity:'));
      $slash = strpos($rest, '/');
      if ($slash !== FALSE) {
        $type = substr($rest, 0, $slash);
        $id = strtok(substr($rest, $slash + 1), '?#');
        if ($type !== '' && $id !== '' && $id !== FALSE && $this->entityTypeManager->hasDefinition($type)) {
          $target = $this->entityTypeManager->getStorage($type)->load($id);
          if ($target instanceof EntityInterface) {
            $value['uri'] = sprintf('entity:%s/uuid:%s', $type, $target->uuid());
          }
        }
      }
    }
    return $value;
  }

  /**
   * Serializes a scalar item, dropping computed and source-local keys.
   */
  private function serializeScalarItem(FieldItemInterface $item): ?array {
    $value = $item->getValue();
    foreach (self::STRIPPED_ITEM_KEYS as $key) {
      unset($value[$key]);
    }
    if ($value === []) {
      return NULL;
    }
    return $value;
  }

  /**
   * Resolves the target entity for a reference item.
   */
  private function resolveTarget(FieldItemInterface $item, string $field_type): ?EntityInterface {
    if (isset($item->entity) && $item->entity instanceof EntityInterface) {
      return $item->entity;
    }
    $target_type = $this->targetEntityTypeFromDefinition($item, $field_type);
    if ($target_type === NULL || !$this->entityTypeManager->hasDefinition($target_type)) {
      return NULL;
    }
    $loaded = $this->entityTypeManager->getStorage($target_type)->load($item->target_id);
    return $loaded instanceof EntityInterface ? $loaded : NULL;
  }

  /**
   * Returns the target entity type declared on the field definition.
   */
  private function targetEntityTypeFromDefinition(FieldItemInterface $item, string $field_type): ?string {
    $definition = $item->getFieldDefinition();
    $target = $definition->getSetting('target_type');
    if (is_string($target) && $target !== '') {
      return $target;
    }
    return in_array($field_type, ['file', 'image'], TRUE) ? 'file' : NULL;
  }

  /**
   * Returns the entity revision ID as a string, or NULL when not versioned.
   */
  private function revisionId(ContentEntityInterface $entity): ?string {
    return method_exists($entity, 'getRevisionId') && $entity->getRevisionId() !== NULL
      ? (string) $entity->getRevisionId()
      : NULL;
  }

  /**
   * Returns the entity's revision log message, or NULL when absent.
   */
  private function revisionLog(ContentEntityInterface $entity): ?string {
    if (!$entity->hasField('revision_log_message') && !$entity->hasField('revision_log')) {
      return NULL;
    }
    $field = $entity->hasField('revision_log_message') ? 'revision_log_message' : 'revision_log';
    $value = $entity->get($field)->value;
    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Resolves the revision author's UUID rather than the local user ID.
   */
  private function revisionUserUuid(ContentEntityInterface $entity): ?string {
    if (!$entity->hasField('revision_uid')) {
      return NULL;
    }
    $uid = $entity->get('revision_uid')->target_id;
    if ($uid === NULL || $uid === '') {
      return NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return $user instanceof EntityInterface ? (string) $user->uuid() : NULL;
  }

  /**
   * Returns the moderation_state value when the field exists on the entity.
   */
  private function moderationState(ContentEntityInterface $entity): ?string {
    if (!$entity->hasField('moderation_state')) {
      return NULL;
    }
    $value = $entity->get('moderation_state')->value;
    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Returns a timestamp field's value as an integer, or NULL when unset.
   */
  private function timestamp(ContentEntityInterface $entity, string $field): ?int {
    if (!$entity->hasField($field)) {
      return NULL;
    }
    $value = $entity->get($field)->value;
    return is_numeric($value) ? (int) $value : NULL;
  }

}
