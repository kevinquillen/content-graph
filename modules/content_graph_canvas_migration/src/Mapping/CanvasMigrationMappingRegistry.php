<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Mapping;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Default registry — loads all mappings from config and serves them
 * from an in-process cache.
 *
 * Container service `content_graph_canvas_migration.mapping_registry`.
 * The index is keyed by the `(source_builder, source_type_id)`
 * composite so two builders can declare mappings for identically-
 * named source types without collision (e.g. both Cohesion and
 * Paragraphs might have a "hero" type id; the registry keeps them
 * separate by source_builder).
 *
 * Mapping configs are loaded lazily on first access; subsequent
 * lookups are O(1) array reads. The cache is per-request — config
 * changes during a long-running drush command pick up on the next
 * service request through the container.
 */
final class CanvasMigrationMappingRegistry implements CanvasMigrationMappingRegistryInterface {

  /**
   * @var array<string, array<string, CanvasMigrationMappingInterface>>|null
   *   Two-level index: [source_builder][source_type_id] => mapping.
   */
  private ?array $index = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function findBySource(string $sourceBuilder, string $sourceTypeId): ?CanvasMigrationMappingInterface {
    return $this->loadIndex()[$sourceBuilder][$sourceTypeId] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function allFor(string $sourceBuilder): array {
    return $this->loadIndex()[$sourceBuilder] ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function missingFor(string $sourceBuilder, array $referencedIds): array {
    $forBuilder = $this->loadIndex()[$sourceBuilder] ?? [];
    $missing = [];
    foreach (array_unique($referencedIds) as $id) {
      if (!isset($forBuilder[$id])) {
        $missing[] = $id;
      }
    }
    sort($missing);
    return $missing;
  }

  /**
   * Loads (or returns the cached) two-level
   * source_builder → source_type_id → mapping index.
   *
   * @return array<string, array<string, CanvasMigrationMappingInterface>>
   */
  private function loadIndex(): array {
    if ($this->index !== NULL) {
      return $this->index;
    }
    $this->index = [];
    $storage = $this->entityTypeManager->getStorage('canvas_migration_mapping');
    foreach ($storage->loadMultiple() as $mapping) {
      if (!$mapping instanceof CanvasMigrationMappingInterface) {
        continue;
      }
      $sourceId = $mapping->getSourceTypeId();
      $builder = $mapping->getSourceBuilder();
      if ($sourceId === '' || $builder === '') {
        continue;
      }
      $this->index[$builder][$sourceId] = $mapping;
    }
    return $this->index;
  }

}
