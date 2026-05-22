<?php

declare(strict_types=1);

namespace Drupal\content_graph;

/**
 * Defines graph traversal operations.
 */
interface GraphTraversalInterface {

  /**
   * Builds the outgoing dependency closure for graph roots.
   *
   * @param array $roots
   *   Root selectors. Each root requires entity_type and uuid, and may include
   *   revision_id and langcode for revision-specific traversal.
   * @param int $maxDepth
   *   The maximum outgoing edge depth to follow.
   *
   * @return array
   *   A graph result containing entities, edges, missing dependencies, and
   *   cycles.
   */
  public function dependencyClosure(array $roots, int $maxDepth = 50): array;

}
