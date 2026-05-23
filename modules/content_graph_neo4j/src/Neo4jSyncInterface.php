<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j;

/**
 * Contract for mirroring the content_graph projection into Neo4j.
 *
 * One-way: Drupal is the source of truth; Neo4j is a derived view.
 * All operations are idempotent so retries on partial failures don't
 * corrupt the mirror.
 */
interface Neo4jSyncInterface {

  /**
   * Upserts one entity + all its outgoing edges into Neo4j.
   *
   * @param string $entityType
   *   The Drupal entity type id.
   * @param string $uuid
   *   The entity UUID.
   */
  public function syncEntity(string $entityType, string $uuid): void;

  /**
   * Removes an entity and its incident relationships from Neo4j.
   *
   * @param string $entityType
   *   The Drupal entity type id.
   * @param string $uuid
   *   The entity UUID.
   */
  public function deleteEntity(string $entityType, string $uuid): void;

  /**
   * Reconciles entire entity types from the SQL projection to Neo4j.
   *
   * Walks `content_graph_entity` paginated, upserting each row. The
   * progress callback (when supplied) is invoked once per page with
   * (entitiesSyncedSoFar, totalEntities).
   *
   * @param list<string> $entityTypes
   *   Entity type ids to reconcile, or [] for every type.
   * @param callable|null $progress
   *   Optional callback invoked with (int $current, int $total).
   *
   * @return array{entities: int, edges: int, deleted: int}
   *   Counts of rows pushed.
   */
  public function bulkSync(array $entityTypes = [], ?callable $progress = NULL): array;

  /**
   * Drops every node + relationship this module owns from Neo4j.
   *
   * Scoped to nodes carrying the `:Entity` or `:File` label so other
   * graphs in the same Neo4j database are untouched.
   */
  public function purge(): void;

  /**
   * Creates the uniqueness constraints used by this module's nodes.
   *
   * Idempotent (`IF NOT EXISTS`). Called automatically on first sync
   * and exposed publicly so install hooks and tests can pre-create.
   */
  public function ensureConstraints(): void;

}
