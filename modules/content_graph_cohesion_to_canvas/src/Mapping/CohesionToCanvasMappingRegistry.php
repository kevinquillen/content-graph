<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Mapping;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Default registry — loads all mappings from config and serves them
 * from an in-process cache.
 *
 * Container service `content_graph_cohesion_to_canvas.mapping_registry`.
 * Mapping configs are loaded lazily on first access; subsequent
 * lookups are O(1) array reads. The cache is per-request — config
 * changes during a long-running drush command pick up on the next
 * service request through the container.
 */
final class CohesionToCanvasMappingRegistry implements CohesionToCanvasMappingRegistryInterface {

  /**
   * @var array<string, CohesionToCanvasMappingInterface>|null
   */
  private ?array $index = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function findByCohesionComponentId(string $cohesionComponentId): ?CohesionToCanvasMappingInterface {
    return $this->loadIndex()[$cohesionComponentId] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function all(): array {
    return $this->loadIndex();
  }

  /**
   * {@inheritdoc}
   */
  public function missingFor(array $referencedIds): array {
    $index = $this->loadIndex();
    $missing = [];
    foreach (array_unique($referencedIds) as $id) {
      if (!isset($index[$id])) {
        $missing[] = $id;
      }
    }
    sort($missing);
    return $missing;
  }

  /**
   * Loads (or returns the cached) cohesion_component_id → mapping
   * index.
   *
   * @return array<string, CohesionToCanvasMappingInterface>
   */
  private function loadIndex(): array {
    if ($this->index !== NULL) {
      return $this->index;
    }
    $this->index = [];
    $storage = $this->entityTypeManager->getStorage('cohesion_canvas_mapping');
    foreach ($storage->loadMultiple() as $mapping) {
      if (!$mapping instanceof CohesionToCanvasMappingInterface) {
        continue;
      }
      $sourceId = $mapping->getCohesionComponentId();
      if ($sourceId === '') {
        continue;
      }
      $this->index[$sourceId] = $mapping;
    }
    return $this->index;
  }

}
