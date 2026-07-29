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

  /**
   * Returns the entities reachable from one or more roots via outgoing edges.
   *
   * The reachable set is computed in a single recursive Common Table
   * Expression.
   *
   * Lighter than dependencyClosure(): no edge bodies, no revision
   * resolution, no cycle/missing reporting — just the (entity_type,
   * uuid, depth) tuples. Use when you only need to know what's
   * downstream (cluster computation, "Send to Staging" preview
   * counts, headless API existence checks, etc.).
   *
   * Requires the underlying database to support recursive CTEs:
   * MySQL 8.0+, MariaDB 10.2.2+, PostgreSQL 11+, SQLite 3.8.3+.
   *
   * @param array $roots
   *   Root selectors. Each requires entity_type and uuid. Other keys
   *   (revision_id, langcode) are ignored — this method walks the
   *   current projection.
   * @param int $maxDepth
   *   Maximum outgoing-edge depth to follow.
   *
   * @return list<array{entity_type: string, uuid: string, depth: int}>
   *   Reachable entities, deduplicated, with the shortest depth.
   *   Ordered by depth ASC, then entity_type, then uuid.
   */
  public function reachableEntities(array $roots, int $maxDepth = 50): array;

  /**
   * Walks outgoing closures from every entity of the supplied types.
   *
   * Equivalent to calling reachableEntities() with one root per entity of
   * the given types, but the anchor clause stays bounded — a single
   * `entity_type IN (…)` predicate replaces N (entity_type, uuid) pairs.
   * Use for bulk-by-type exports where the typed entities are the
   * "roots" and you want the full transitive closure they reference.
   *
   * @param list<string> $entityTypes
   *   Non-empty list of entity type IDs.
   * @param int $maxDepth
   *   Maximum outgoing-edge depth to follow.
   *
   * @return list<array{entity_type: string, uuid: string, depth: int}>
   *   Reachable entities (including the typed anchors themselves at
   *   depth 0), deduplicated, with the shortest depth.
   */
  public function reachableFromTypes(array $entityTypes, int $maxDepth = 50): array;

  /**
   * Returns the outgoing-closure cluster rooted at one entity.
   *
   * The cluster is the root plus every entity reachable from it
   * via outgoing edges, up to `maxDepth`. Used by the cluster-aware
   * chunker to group entities that must travel together in an
   * export package — clusters are the unit the packer schedules.
   *
   * Thin wrapper over reachableEntities() with a single-root
   * selector; preserved as a named method to document intent at
   * the call site.
   *
   * @return list<array{entity_type: string, uuid: string, depth: int}>
   *   The cluster entities (including the root at depth 0), deduplicated,
   *   with the shortest depth.
   */
  public function clusterFor(string $entityType, string $uuid, int $maxDepth = 50): array;

}
