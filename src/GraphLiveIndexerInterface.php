<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;

/**
 * Defines live recursive graph hydration operations.
 */
interface GraphLiveIndexerInterface {

  /**
   * Indexes a root entity and supported referenced entities recursively.
   *
   * @param \Drupal\Core\Entity\EntityInterface $root
   *   The root entity to hydrate into the graph.
   * @param int $maxDepth
   *   The maximum reference depth to inspect from the root.
   * @param bool $currentOnly
   *   When TRUE, only the default (current) revision of each visited
   *   entity is indexed. When FALSE (default), every known revision of
   *   each visited entity is indexed. Use TRUE for spot-checking a
   *   single export round-trip without paying for full revision history.
   *
   * @return array
   *   Counts keyed by indexed and skipped.
   */
  public function indexDependencyClosure(EntityInterface $root, int $maxDepth = 50, bool $currentOnly = FALSE): array;

}
