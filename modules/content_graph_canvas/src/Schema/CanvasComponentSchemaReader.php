<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas\Schema;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads a Canvas Component config entity's input-prop schema.
 *
 * Canvas's `Component` config entity (e.g. `sdc.haven_theme.heading`)
 * declares its input props' shapes under
 * `versioned_properties.active.settings.prop_field_definitions`.
 * Each prop entry mirrors a Drupal field definition:
 *
 *   "media": {
 *     "field_type": "entity_reference",
 *     "field_storage_settings": { "target_type": "media" },
 *     ...
 *   }
 *
 * The provider and rehydrator both need to know which input prop
 * names correspond to entity_reference shapes (and to which entity
 * type) so they can rewrite local target_ids ↔ portable target_uuids
 * during export/import. This reader is the single place that knows
 * how to extract that info from the Component config.
 *
 * Result is cached per-component-id within a process so a page with
 * 100 instances of `sdc.haven_theme.card-icon` only reads the
 * Component config once.
 */
final class CanvasComponentSchemaReader implements CanvasComponentSchemaReaderInterface {

  /**
   * In-process cache of resolved schemas keyed by component_id.
   *
   * @var array<string, array<string, array{target_type: string, multi_value: bool}>>
   */
  private array $cache = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * Returns the entity-reference prop schemas for one Component.
   *
   * @return array<string, array{target_type: string, multi_value: bool}>
   *   Map keyed by input prop name. Empty array when the Component
   *   has no entity_reference props OR when the Component config
   *   isn't installed on this site (caller can't bind references
   *   without the schema; logs/warns elsewhere).
   *   The `multi_value` flag is best-effort from cardinality settings;
   *   defaults to FALSE when not specified.
   */
  public function entityReferenceProps(string $componentId): array {
    if (isset($this->cache[$componentId])) {
      return $this->cache[$componentId];
    }
    $schemas = [];
    $config = $this->loadComponent($componentId);
    if ($config === NULL) {
      return $this->cache[$componentId] = [];
    }
    $arr = $config->toArray();
    $props = $arr['versioned_properties']['active']['settings']['prop_field_definitions'] ?? NULL;
    if (!is_array($props)) {
      return $this->cache[$componentId] = [];
    }
    foreach ($props as $propName => $propDef) {
      if (!is_array($propDef)) {
        continue;
      }
      // Canvas stores its prop shapes as Drupal field-type definitions.
      // entity_reference is the canonical shape for content references;
      // image/file are subtypes of entity_reference but are stored as
      // dedicated field types by Drupal, so accept those too.
      $fieldType = (string) ($propDef['field_type'] ?? '');
      if (!in_array($fieldType, ['entity_reference', 'entity_reference_revisions', 'file', 'image'], TRUE)) {
        continue;
      }
      $targetType = (string) ($propDef['field_storage_settings']['target_type'] ?? '');
      if ($targetType === '') {
        // file/image fields default to 'file'; older Canvas releases
        // may omit the explicit target_type for those.
        $targetType = in_array($fieldType, ['file', 'image'], TRUE) ? 'file' : '';
      }
      if ($targetType === '') {
        // Genuinely no resolvable target_type — skip rather than emit
        // an edge we can't follow.
        continue;
      }
      $cardinality = (int) ($propDef['field_storage_settings']['cardinality']
        ?? $propDef['cardinality']
        ?? 1);
      $schemas[(string) $propName] = [
        'target_type' => $targetType,
        // -1 means unlimited; treat as multi-value.
        'multi_value' => $cardinality !== 1,
      ];
    }
    return $this->cache[$componentId] = $schemas;
  }

  /**
   * Convenience: returns TRUE when at least one prop is a reference.
   */
  public function hasEntityReferenceProps(string $componentId): bool {
    return $this->entityReferenceProps($componentId) !== [];
  }

  /**
   * Loads the Component config by id, or NULL when missing.
   *
   * Missing happens when content references a component_id that the
   * target site hasn't deployed (config drift). The provider /
   * rehydrator log warnings in that case; we just return empty
   * schemas so they fall through cleanly.
   */
  private function loadComponent(string $componentId): ?object {
    if (!$this->entityTypeManager->hasDefinition('component')) {
      return NULL;
    }
    $config = $this->entityTypeManager->getStorage('component')->load($componentId);
    return is_object($config) ? $config : NULL;
  }

}
