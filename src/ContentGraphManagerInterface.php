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
   * Indexes an entity now, falling back to the queue on failure.
   *
   * This is what the entity save hooks call. The projection is what the
   * planner compares to decide whether anything changed, so an index that
   * lags the content it describes makes a push report success while
   * shipping nothing: the package carries the new values but advertises
   * the old hash, the far side agrees it matches, and the change is
   * silently skipped. Indexing costs tens of milliseconds even for a
   * Layout Builder node with six inline blocks, which is noise against an
   * entity save, so there is nothing to be gained by deferring it.
   *
   * Indexing must never cost an editor their save, so any failure is
   * logged and the entity is queued instead of thrown.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to index.
   */
  public function indexNow(EntityInterface $entity): void;

  /**
   * Defers subsequent hook-driven indexing to the queue.
   *
   * For bulk paths, migrations, backfills and rebuilds, where thousands of
   * entities are touched in one process and per-save latency does matter.
   * Inline indexing stays the default so ordinary editing is correct
   * without anyone remembering to opt in.
   *
   * @param bool $deferred
   *   TRUE to queue, FALSE to index inline.
   */
  public function setDeferred(bool $deferred): void;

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
