<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas\Rehydrator;

use Psr\Log\LoggerInterface;
use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph\Import\FieldRehydratorInterface;
use Drupal\content_graph_canvas\Schema\CanvasComponentSchemaReaderInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Rehydrates `component_tree` field values on import.
 *
 * The export side (`CanvasPageProvider::serializeForPackage`)
 * rewrote each component item's `inputs` JSON so reference values
 * use `target_uuid` instead of `target_id`. On import the inverse
 * runs here: resolve each target_uuid against the local site via
 * the EntityMatcher, replace with target_id.
 *
 * Why this is the rehydrator's job rather than the applier's:
 *
 * - The `inputs` column is JSON, not a Drupal reference. The
 *   applier's generic reference-handling path looks at item keys
 *   `target_entity_type` + `target_uuid` for first-class
 *   entity_reference field items. It doesn't recursively walk
 *   inside JSON columns. That's what this rehydrator adds.
 * - The schema needed to know WHICH inputs are references lives in
 *   the target's Component config. The rehydrator reads the same
 *   schema reader the provider used on export — symmetric design.
 *
 * Failure modes:
 *
 * - **Component config missing on target**: schemaReader returns
 *   an empty map. The rehydrator passes the item's inputs through
 *   unchanged (still in target_uuid shape). At render time the
 *   prop value won't bind correctly. We log a warning per item so
 *   operators see the config-drift issue. Same governance rule as
 *   Site Studio's componentId requirement: deploy config first.
 * - **target_uuid not resolvable on target**: drop the reference
 *   from that input prop. Log a warning. The component instance
 *   still applies; that one prop will be empty.
 */
final readonly class ComponentTreeFieldRehydrator implements FieldRehydratorInterface {

  public function __construct(
    private EntityMatcherInterface $matcher,
    private CanvasComponentSchemaReaderInterface $schemaReader,
    private LoggerChannelFactoryInterface $loggerFactory,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function supportsFieldType(string $fieldType): bool {
    return $fieldType === 'component_tree';
  }

  /**
   * {@inheritdoc}
   */
  public function rehydrate(string $fieldName, array $packagedValues): array {
    $logger = $this->loggerFactory->get('content_graph_canvas');
    $warnings = [];
    $values = [];
    foreach ($packagedValues as $delta => $item) {
      if (!is_array($item)) {
        continue;
      }
      $componentId = (string) ($item['component_id'] ?? '');
      $inputsRaw = $item['inputs'] ?? NULL;
      if ($componentId === '' || $inputsRaw === NULL || $inputsRaw === '') {
        // Item carries no inputs — pass through. Skipping it would
        // drop layout structure that doesn't have content.
        $values[] = $item;
        continue;
      }
      $inputs = $this->decodeInputs($inputsRaw);
      if ($inputs === NULL) {
        $warnings[] = sprintf(
          'component_tree delta %d: inputs JSON could not be decoded — leaving item as-is.',
          (int) $delta,
        );
        $values[] = $item;
        continue;
      }
      $rewritten = $this->rewriteInputsForApply(
        $inputs,
        $componentId,
        (int) $delta,
        $warnings,
        $logger,
      );
      $item['inputs'] = json_encode($rewritten, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      $values[] = $item;
    }
    return ['values' => $values, 'warnings' => $warnings];
  }

  /**
   * Resolves UUID-shaped reference values back to local target_ids.
   *
   * @param array<string, mixed> $inputs
   *   Decoded inputs JSON from one component_tree item.
   * @param string $componentId
   *   Component config id; used to look up the prop schema.
   * @param int $delta
   *   The component_tree item delta; used for log and warning context.
   * @param list<string> $warnings
   *   Mutable warning list; appended to when a reference can't resolve.
   * @param \Psr\Log\LoggerInterface $logger
   *   Channel used to log the config-drift pass-through notice.
   *
   * @return array<string, mixed>
   *   Inputs with reference items translated to local target_id shape.
   */
  private function rewriteInputsForApply(
    array $inputs,
    string $componentId,
    int $delta,
    array &$warnings,
    LoggerInterface $logger,
  ): array {
    $refProps = $this->schemaReader->entityReferenceProps($componentId);
    if ($refProps === []) {
      // Either the target's Component config is missing (config
      // drift) OR the component genuinely has no entity-ref props.
      // Either way, nothing to rewrite — pass through unchanged.
      $logger->info(
        'component_tree delta %delta component %cid: schema reader returned no entity-reference props; inputs pass through unchanged.',
        ['%delta' => $delta, '%cid' => $componentId],
      );
      return $inputs;
    }
    foreach ($refProps as $propName => $propSchema) {
      if (!array_key_exists($propName, $inputs)) {
        continue;
      }
      $value = $inputs[$propName];
      $inputs[$propName] = $this->translateValueToLocalId(
        $value,
        (string) $propSchema['target_type'],
        $componentId,
        $propName,
        $delta,
        $warnings,
      );
    }
    return $inputs;
  }

  /**
   * Translates a single-or-multi prop value to local target_id shape.
   *
   * Inverse of CanvasPageProvider::translateValueLocalIdToUuid.
   *
   * @param mixed $value
   *   The prop value from decoded inputs; single item, list, or null.
   * @param string $targetType
   *   The entity type the prop references (from schema).
   * @param string $componentId
   *   Component config id; used for warning context.
   * @param string $propName
   *   The input-prop name being translated; used for warning context.
   * @param int $delta
   *   The component_tree item delta; used for warning context.
   * @param list<string> $warnings
   *   Mutable warning list; appended to when a reference can't resolve.
   *
   * @return mixed
   *   Rewritten value, same shape as input.
   */
  private function translateValueToLocalId(
    mixed $value,
    string $targetType,
    string $componentId,
    string $propName,
    int $delta,
    array &$warnings,
  ): mixed {
    if ($value === NULL || $value === '' || $value === []) {
      return $value;
    }
    if (is_array($value) && array_key_exists('target_uuid', $value)) {
      return $this->translateSingleReference($value, $targetType, $componentId, $propName, $delta, $warnings);
    }
    if (is_array($value) && array_is_list($value)) {
      $out = [];
      foreach ($value as $item) {
        if (is_array($item) && array_key_exists('target_uuid', $item)) {
          $out[] = $this->translateSingleReference($item, $targetType, $componentId, $propName, $delta, $warnings);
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
   * Translates one `{target_uuid: ...}` item back to `{target_id: ...}`.
   *
   * @param array<string, mixed> $item
   *   One reference item in `{target_uuid: ...}` shape.
   * @param string $targetType
   *   The entity type the prop references (from schema).
   * @param string $componentId
   *   Component config id; used for warning context.
   * @param string $propName
   *   The input-prop name being translated; used for warning context.
   * @param int $delta
   *   The component_tree item delta; used for warning context.
   * @param list<string> $warnings
   *   Mutable warning list; appended to when the uuid can't resolve.
   *
   * @return array<string, mixed>
   *   The item with target_uuid swapped for a local target_id.
   */
  private function translateSingleReference(
    array $item,
    string $targetType,
    string $componentId,
    string $propName,
    int $delta,
    array &$warnings,
  ): array {
    $uuid = (string) ($item['target_uuid'] ?? '');
    unset($item['target_uuid'], $item['target_entity_type']);
    if ($uuid === '') {
      return $item;
    }
    $entity = $this->matcher->match($targetType, $uuid);
    if ($entity === NULL) {
      $warnings[] = sprintf(
        'component_tree delta %d component %s prop %s: target %s:%s could not be resolved on the target site; reference dropped from inputs.',
        $delta,
        $componentId,
        $propName,
        $targetType,
        $uuid,
      );
      return $item;
    }
    return ['target_id' => (string) $entity->id()] + $item;
  }

  /**
   * Decodes the inputs JSON safely.
   */
  private function decodeInputs(mixed $inputsRaw): ?array {
    if (is_array($inputsRaw)) {
      return $inputsRaw;
    }
    if (!is_string($inputsRaw)) {
      return NULL;
    }
    try {
      $decoded = json_decode($inputsRaw, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }
    return is_array($decoded) ? $decoded : NULL;
  }

}
