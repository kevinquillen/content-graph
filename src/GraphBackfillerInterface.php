<?php

declare(strict_types=1);

namespace Drupal\content_graph;

/**
 * Indexes every existing entity of a type into the content graph.
 *
 * Provider submodules call this from their install hook so enabling
 * the submodule retroactively populates the graph projection for
 * entities that already existed before the submodule was installed.
 */
interface GraphBackfillerInterface {

  /**
   * Backfills one entity type.
   *
   * @param string $entityType
   *   The Drupal entity type ID to index.
   *
   * @return int
   *   Number of revisions written across all entities of the type.
   */
  public function backfill(string $entityType): int;

}
