<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas\Plugin\ContentGraphProvider;

use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\content_graph\Text\RichTextEmbedWalkerInterface;
use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\content_graph_canvas\Schema\CanvasComponentSchemaReaderInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides graph support for Drupal Canvas `canvas_page` entities.
 *
 * Canvas's storage is structurally cleaner than Cohesion's: the
 * component tree is materialized as multiple field items in a
 * `component_tree` field rather than a single JSON blob. Each item
 * has explicit columns (`parent_uuid`, `slot`, `uuid`, `component_id`,
 * `component_version`, `inputs`, `label`) where:
 *
 * - The tree shape is encoded in parent_uuid + slot per item, NOT
 *   in nested JSON. The default field walker iterates items the same
 *   way it iterates any multi-value field.
 * - `component_id` is a stable machine name referencing a Component
 *   CONFIG entity (e.g. `sdc.haven_theme.heading`). Config travels
 *   via Drupal's standard config sync, not content_graph.
 * - `inputs` is a JSON column carrying the per-instance prop values.
 *   Drupal's standard entity_reference field shape lives inside
 *   (e.g. `{"media": {"target_id": "5"}}`), using LOCAL ids.
 *
 * The local-id problem: target_ids change across sites. The provider
 * rewrites them on serialization to use target_uuids, consulting
 * each Component's declared prop schema to know WHICH inputs are
 * entity references and WHAT entity type they target. The rehydrator
 * (`ComponentTreeFieldRehydrator`) does the inverse on import.
 *
 * Config dependency: as with Site Studio, the operator must deploy
 * the Component config to the target BEFORE pushing content. Without
 * it, the schema reader returns empty maps and the references
 * silently fail to translate. The README spells this out.
 */
#[ContentGraphProvider(
  id: 'canvas_page',
  label: new TranslatableMarkup('Canvas page provider'),
  priority: 40,
)]
final class CanvasPageProvider extends DefaultEntityProvider {

  /**
   * The field-name attributed to edges discovered from component_tree.
   *
   * Edges emitted by walking inputs JSON aren't real Drupal field
   * items in their own right — they're refs embedded inside a
   * component_tree item's `inputs` column. The synthetic field_name
   * lets operators trace which edges came from input-prop walking
   * vs whatever standard fields a canvas_page might also carry.
   */
  private const COMPONENT_INPUTS_FIELD_NAME = 'components.inputs';

  /**
   * Synthetic field_type for input-walked edges.
   */
  private const COMPONENT_INPUTS_FIELD_TYPE = 'canvas_component_input';

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    EntityTypeManagerInterface $entityTypeManager,
    ContentEntitySerializerInterface $packageSerializer,
    private readonly CanvasComponentSchemaReaderInterface $schemaReader,
    private readonly LoggerChannelInterface $logger,
    ?RichTextEmbedWalkerInterface $richTextEmbedWalker = NULL,
    ?FieldTypeClassifier $fieldTypeClassifier = NULL,
    ?PathValidatorInterface $pathValidator = NULL,
    private readonly ?AutoSaveManager $autoSaveManager = NULL,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $entityTypeManager,
      $packageSerializer,
      $richTextEmbedWalker,
      $fieldTypeClassifier,
      $pathValidator,
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get(ContentEntitySerializerInterface::class),
      $container->get('content_graph_canvas.component_schema_reader'),
      $container->get('logger.factory')->get('content_graph_canvas'),
      $container->get(RichTextEmbedWalkerInterface::class),
      $container->get(FieldTypeClassifier::class),
      $container->get('path.validator'),
      // Nullable so an older Canvas without the auto-save manager, or a
      // kernel test that does not register it, still builds packages.
      $container->has(AutoSaveManager::class) ? $container->get(AutoSaveManager::class) : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity instanceof ContentEntityInterface
      && $entity->getEntityTypeId() === 'canvas_page';
  }

  /**
   * {@inheritdoc}
   *
   * After the default serialization, walk each component_tree item's
   * inputs JSON and rewrite reference values to use target_uuid
   * instead of target_id. The package's `inputs` column then carries
   * portable identifiers; the rehydrator on import translates back.
   */
  public function serializeForPackage(EntityInterface $entity): array {
    $payload = parent::serializeForPackage($entity);
    if ($payload === []) {
      return $payload;
    }
    if (!$entity instanceof ContentEntityInterface) {
      return $payload;
    }

    $this->warnOnPendingAutoSave($entity, $payload);

    // Rewrite the components field's per-item inputs JSON in the
    // already-serialized payload. The default serializer emits each
    // field item's columns as an array; we mutate the `inputs` key
    // in-place per item.
    $componentsField = $payload['fields']['components'] ?? NULL;
    if (!is_array($componentsField) || !isset($componentsField['values']) || !is_array($componentsField['values'])) {
      return $payload;
    }
    foreach ($componentsField['values'] as $delta => $itemValues) {
      if (!is_array($itemValues)) {
        continue;
      }
      $componentId = (string) ($itemValues['component_id'] ?? '');
      $inputsRaw = $itemValues['inputs'] ?? NULL;
      if ($componentId === '' || $inputsRaw === NULL || $inputsRaw === '') {
        continue;
      }
      $inputs = $this->decodeInputs($inputsRaw, $entity->uuid(), $delta);
      if ($inputs === NULL) {
        continue;
      }
      $rewritten = $this->rewriteInputsForExport($inputs, $componentId, (string) $entity->uuid(), $delta);
      // Re-encode. Preserve the source's JSON shape (Canvas stores
      // it as JSON string, not parsed array).
      $payload['fields']['components']['values'][$delta]['inputs'] = json_encode($rewritten, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    return $payload;
  }

  /**
   * Warns when the page carries Canvas edits that were never published.
   *
   * Canvas keeps work in progress in its own key-value store rather
   * than on the entity, so what an editor sees in the builder can be
   * ahead of what is saved. Packaging reads the saved field, which is
   * the right choice: promoting someone's half-finished work by
   * accident is worse than omitting it.
   *
   * Omitting it silently is the problem. Without this the package
   * builds cleanly, reports success, and simply does not contain what
   * the editor was looking at when they asked for it, which surfaces
   * later as "I promoted it and my changes are missing".
   *
   * A warning rather than a refusal: exporting the published state is
   * legitimate and often exactly what was wanted.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The page being packaged.
   * @param array<string, mixed> $payload
   *   The payload to append to; the builder surfaces its `warnings`.
   */
  private function warnOnPendingAutoSave(ContentEntityInterface $entity, array &$payload): void {
    if ($this->autoSaveManager === NULL) {
      return;
    }

    try {
      $draft = $this->autoSaveManager->getAutoSaveEntity($entity);
    }
    catch (\Throwable $exception) {
      // Never fail an export over an advisory check.
      $this->logger->warning('Could not read Canvas auto-save state for @uuid: @message', [
        '@uuid' => (string) $entity->uuid(),
        '@message' => $exception->getMessage(),
      ]);

      return;
    }

    if ($draft->isEmpty()) {
      return;
    }

    $payload['warnings'][] = sprintf(
      'Canvas page "%s" has unpublished changes in the builder. The package carries the last saved version, not those edits.',
      (string) $entity->label(),
    );
  }

  /**
   * {@inheritdoc}
   *
   * The default provider walks standard field types (entity_reference,
   * link, file, image). For Canvas, we ALSO walk each component_tree
   * item's `inputs` JSON to surface entity references embedded inside.
   * The schema reader tells us which input prop names are refs and
   * to which entity type.
   */
  public function discoverEdges(EntityInterface $entity): array {
    $edges = parent::discoverEdges($entity);
    if (!$entity instanceof ContentEntityInterface) {
      return $edges;
    }
    if (!$entity->hasField('components') || $entity->get('components')->isEmpty()) {
      return $edges;
    }
    $sourceRevisionId = method_exists($entity, 'getRevisionId') ? $entity->getRevisionId() : NULL;
    $sourceLangcode = $entity->language()->getId();
    $sourceUuid = (string) $entity->uuid();
    $sourceEntityType = $entity->getEntityTypeId();

    foreach ($entity->get('components') as $delta => $item) {
      $values = $item->getValue();
      $componentId = (string) ($values['component_id'] ?? '');
      $inputsRaw = $values['inputs'] ?? NULL;
      if ($componentId === '' || $inputsRaw === NULL || $inputsRaw === '') {
        continue;
      }
      $inputs = $this->decodeInputs($inputsRaw, $sourceUuid, $delta);
      if ($inputs === NULL) {
        continue;
      }
      $refs = $this->extractReferencesFromInputs($inputs, $componentId);
      foreach ($refs as $offset => $ref) {
        $edges[] = [
          'source_entity_type' => $sourceEntityType,
          'source_uuid' => $sourceUuid,
          'source_revision_id' => $sourceRevisionId !== NULL ? (string) $sourceRevisionId : NULL,
          'source_langcode' => $sourceLangcode,
          // Mash the delta into the synthetic field_name so multi-
          // item walks have unique (field_name, delta) keys.
          'field_name' => self::COMPONENT_INPUTS_FIELD_NAME,
          'field_type' => self::COMPONENT_INPUTS_FIELD_TYPE,
          'delta' => $delta * 1000 + $offset,
          'target_entity_type' => $ref['target_type'],
          'target_uuid' => $ref['uuid'],
          'target_id' => $ref['target_id'],
          'target_revision_id' => NULL,
          'edge_kind' => 'canvas_component_input',
          'required' => 1,
        ];
      }
    }
    return $edges;
  }

  /**
   * Rewrites an inputs array's entity-reference values to use UUIDs.
   *
   * @param array<string, mixed> $inputs
   *   Decoded inputs from one component_tree item.
   * @param string $componentId
   *   Component config id; used to look up the prop schema.
   * @param string $sourceUuid
   *   UUID of the canvas_page being exported; used for log context.
   * @param int $delta
   *   The component_tree item delta; used for log context.
   *
   * @return array<string, mixed>
   *   Inputs with reference props translated to target_uuid shape.
   */
  private function rewriteInputsForExport(array $inputs, string $componentId, string $sourceUuid, int $delta): array {
    $refProps = $this->schemaReader->entityReferenceProps($componentId);
    if ($refProps === []) {
      return $inputs;
    }
    foreach ($refProps as $propName => $propSchema) {
      if (!array_key_exists($propName, $inputs)) {
        continue;
      }
      $value = $inputs[$propName];
      $inputs[$propName] = $this->translateValueLocalIdToUuid(
        $value,
        (string) $propSchema['target_type'],
        $componentId,
        $propName,
        $sourceUuid,
        $delta,
      );
    }
    return $inputs;
  }

  /**
   * Translates one prop's value (single or multi-item) to UUID shape.
   *
   * Drupal's entity_reference field item shape is `{target_id: <id>, ...}`.
   * After export, each item becomes `{target_uuid: <uuid>}` so it
   * can land cross-site. Other item keys (display, alt, title) pass
   * through untouched.
   *
   * @param mixed $value
   *   The original value from inputs JSON. Single item, list of items,
   *   or null.
   * @param string $targetType
   *   The entity type the prop references (from schema).
   * @param string $componentId
   *   Component config id; used for log context.
   * @param string $propName
   *   The input-prop name being translated; used for log context.
   * @param string $sourceUuid
   *   UUID of the canvas_page being exported; used for log context.
   * @param int $delta
   *   The component_tree item delta; used for log context.
   *
   * @return mixed
   *   Rewritten value, same shape as input.
   */
  private function translateValueLocalIdToUuid(
    mixed $value,
    string $targetType,
    string $componentId,
    string $propName,
    string $sourceUuid,
    int $delta,
  ): mixed {
    if ($value === NULL || $value === '' || $value === []) {
      return $value;
    }
    // Single-item shape: a flat array with target_id at the root.
    if (is_array($value) && array_key_exists('target_id', $value)) {
      return $this->translateSingleReference($value, $targetType, $componentId, $propName, $sourceUuid, $delta);
    }
    // Multi-item shape: list of objects each with target_id.
    if (is_array($value) && array_is_list($value)) {
      $out = [];
      foreach ($value as $item) {
        if (is_array($item) && array_key_exists('target_id', $item)) {
          $out[] = $this->translateSingleReference($item, $targetType, $componentId, $propName, $sourceUuid, $delta);
        }
        else {
          $out[] = $item;
        }
      }
      return $out;
    }
    return $value;
  }

  /**
   * Translates one `{target_id: ...}` item to `{target_uuid: ...}`.
   *
   * Sidecar keys (display, alt, title, width, height) pass through.
   * When the local entity can't be loaded (e.g. it was deleted on
   * source), we DROP target_id and leave the rest — the apply side
   * will surface this as a missing-dependency warning.
   *
   * @return array<string, mixed>
   *   The item with target_id replaced by target_uuid, sidecars kept.
   */
  private function translateSingleReference(
    array $item,
    string $targetType,
    string $componentId,
    string $propName,
    string $sourceUuid,
    int $delta,
  ): array {
    $localId = $item['target_id'] ?? NULL;
    unset($item['target_id']);
    if ($localId === NULL || $localId === '') {
      return $item;
    }
    $uuid = $this->resolveUuidForLocalId($targetType, (string) $localId);
    if ($uuid === NULL) {
      $this->logger->warning(
        'Canvas inputs ref in canvas_page %page delta %delta component %component prop %prop: target_id %id of type %type could not be resolved on source — reference dropped from package.',
        [
          '%page' => $sourceUuid,
          '%delta' => $delta,
          '%component' => $componentId,
          '%prop' => $propName,
          '%id' => $localId,
          '%type' => $targetType,
        ],
      );
      return $item;
    }
    return ['target_uuid' => $uuid, 'target_entity_type' => $targetType] + $item;
  }

  /**
   * Pulls out (uuid, target_type, target_id) tuples for closure edges.
   *
   * Same walking as rewriteInputsForExport but instead of mutating
   * the inputs we just yield the references we'd emit edges for.
   *
   * @return list<array{target_type: string, uuid: string, target_id: string|null}>
   *   Reference tuples for each resolvable target in the inputs.
   */
  private function extractReferencesFromInputs(array $inputs, string $componentId): array {
    $refProps = $this->schemaReader->entityReferenceProps($componentId);
    if ($refProps === []) {
      return [];
    }
    $out = [];
    foreach ($refProps as $propName => $propSchema) {
      if (!array_key_exists($propName, $inputs)) {
        continue;
      }
      $value = $inputs[$propName];
      $items = $this->normalizeToItemList($value);
      foreach ($items as $item) {
        $localId = $item['target_id'] ?? NULL;
        if ($localId === NULL || $localId === '') {
          continue;
        }
        $targetType = (string) $propSchema['target_type'];
        $uuid = $this->resolveUuidForLocalId($targetType, (string) $localId);
        if ($uuid === NULL) {
          // Walker still emits — closure resolver will surface as
          // missing dependency. Skipping silently would hide the
          // problem from operators.
          continue;
        }
        $out[] = [
          'target_type' => $targetType,
          'uuid' => $uuid,
          'target_id' => (string) $localId,
        ];
      }
    }
    return $out;
  }

  /**
   * Normalizes a single-or-multi-value prop to a list of items.
   *
   * @return list<array<string, mixed>>
   *   The prop value as a list of reference item arrays.
   */
  private function normalizeToItemList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    if (array_key_exists('target_id', $value)) {
      return [$value];
    }
    if (array_is_list($value)) {
      return array_values(array_filter(
        $value,
        static fn (mixed $v): bool => is_array($v) && array_key_exists('target_id', $v),
      ));
    }
    return [];
  }

  /**
   * Decodes an inputs JSON string (or already-decoded array) safely.
   */
  private function decodeInputs(mixed $inputsRaw, string $sourceUuid, int $delta): ?array {
    if (is_array($inputsRaw)) {
      return $inputsRaw;
    }
    if (!is_string($inputsRaw)) {
      return NULL;
    }
    try {
      $decoded = json_decode($inputsRaw, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      $this->logger->warning(
        'canvas_page %uuid delta %delta: inputs JSON could not be decoded — leaving raw. (%msg)',
        ['%uuid' => $sourceUuid, '%delta' => $delta, '%msg' => $e->getMessage()],
      );
      return NULL;
    }
    return is_array($decoded) ? $decoded : NULL;
  }

  /**
   * Resolves a local entity ID to its UUID on the source.
   */
  private function resolveUuidForLocalId(string $entityType, string $localId): ?string {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }
    $entity = $this->entityTypeManager->getStorage($entityType)->load($localId);
    return $entity instanceof EntityInterface ? (string) $entity->uuid() : NULL;
  }

}
