<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb;

/**
 * Contract for mirroring content_graph data into ArangoDB.
 *
 * Mirrors the content_graph projection plus entity JSON payloads. One-way:
 * Drupal is the source of truth; ArangoDB is a derived view. All operations
 * are idempotent so retries on partial failures don't corrupt the mirror.
 *
 * Distinct from Neo4jSyncInterface in that syncEntity stores the
 * normalized field payload alongside graph metadata, taking advantage
 * of ArangoDB's multi-model store.
 */
interface ArangoDbSyncInterface {

  /**
   * Creates the module-owned collections + named graph in ArangoDB.
   *
   * Idempotent — existing collections/graph definitions are left
   * untouched. Exposed publicly so install hooks and tests can
   * pre-create.
   */
  public function ensureSchema(): void;

  /**
   * Upserts one entity (document + outgoing edges) into ArangoDB.
   *
   * Loads the entity from Drupal, runs it through the same
   * SensitiveFieldRedactor + GraphNormalizer the package builder
   * uses, and stores the resulting JSON in the entities collection.
   */
  public function syncEntity(string $entityType, string $uuid): void;

  /**
   * Removes an entity document + its incident edges.
   */
  public function deleteEntity(string $entityType, string $uuid): void;

  /**
   * Reconciles entire entity types from the SQL projection to ArangoDB.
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
   * Drops every collection this module owns.
   *
   * Other ArangoDB collections / databases are untouched.
   */
  public function purge(): void;

}
