<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;

/**
 * Defines the high-level content graph service contract.
 */
interface ContentGraphManagerInterface {

  /**
   * Queues an entity insert or update for graph indexing.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to index asynchronously.
   */
  public function queueUpsert(EntityInterface $entity): void;

  /**
   * Queues an entity delete for graph cleanup.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The deleted entity.
   */
  public function queueDelete(EntityInterface $entity): void;

  /**
   * Indexes one entity immediately.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to index.
   */
  public function indexEntity(EntityInterface $entity): void;

  /**
   * Deletes one entity from active graph traversal immediately.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to mark deleted in the graph.
   */
  public function deleteEntity(EntityInterface $entity): void;

  /**
   * Builds a deterministic export preview for graph roots.
   *
   * @param array $roots
   *   Root selectors. Each root requires entity_type and uuid, and may include
   *   revision_id and langcode.
   *
   * @return array
   *   The export preview payload.
   */
  public function exportPreview(array $roots): array;

}
