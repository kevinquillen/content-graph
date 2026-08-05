<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\content_graph\Query\CommonTableExpressionQuery;

/**
 * Traverses graph edges from root entities to outgoing dependencies.
 */
final readonly class GraphTraversal implements GraphTraversalInterface {

  /**
   * Constructs a graph traversal service.
   *
   * @param \Drupal\content_graph\GraphDatabaseInterface $database
   *   The graph database gateway.
   */
  public function __construct(
    private GraphDatabaseInterface $database,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function dependencyClosure(array $roots, int $maxDepth = 50): array {
    $entities = [];
    $edges = [];
    $missing = [];
    $cycles = [];
    $visited = [];
    $stack = [];

    foreach ($this->sortedRoots($roots) as $root) {
      $this->walk(
        $root['entity_type'],
        $root['uuid'],
        $root['revision_id'] ?? NULL,
        $root['langcode'] ?? NULL,
        0,
        $maxDepth,
        [],
        $stack,
        $visited,
        $entities,
        $edges,
        $missing,
        $cycles
      );
    }

    $entities = array_values($entities);
    $edges = array_values($edges);
    $missing = array_values($missing);
    $cycles = array_values($cycles);
    usort($entities, fn (array $a, array $b): int => $this->key($a['entity_type'], $a['uuid']) <=> $this->key($b['entity_type'], $b['uuid']));
    usort(
      $edges,
      fn (array $a, array $b): int => [
        $a['source_entity_type'],
        $a['source_uuid'],
        $a['field_name'],
        (int) $a['delta'],
      ] <=> [
        $b['source_entity_type'],
        $b['source_uuid'],
        $b['field_name'],
        (int) $b['delta'],
      ]
    );
    usort($missing, fn (array $a, array $b): int => $this->key($a['target_entity_type'], (string) ($a['target_uuid'] ?? $a['target_id'] ?? '')) <=> $this->key($b['target_entity_type'], (string) ($b['target_uuid'] ?? $b['target_id'] ?? '')));
    usort($cycles, fn (array $a, array $b): int => implode('>', $a['path']) <=> implode('>', $b['path']));

    return [
      'entities' => $entities,
      'edges' => $edges,
      'missing' => $missing,
      'cycles' => $cycles,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function reachableEntities(array $roots, int $maxDepth = 50): array {
    if ($roots === []) {
      return [];
    }
    // Build OR-of-equality clauses for the anchor. Each root needs a
    // pair of bind variables; numeric suffixing keeps the placeholder
    // names unique without leaking caller-supplied identifiers into
    // the SQL string.
    $bindings = [':max_depth' => $maxDepth];
    $clauses = [];
    foreach (array_values($roots) as $index => $root) {
      if (!isset($root['entity_type'], $root['uuid'])) {
        continue;
      }
      $typeKey = sprintf(':root_type_%d', $index);
      $uuidKey = sprintf(':root_uuid_%d', $index);
      $clauses[] = sprintf('(entity_type = %s AND uuid = %s)', $typeKey, $uuidKey);
      $bindings[$typeKey] = (string) $root['entity_type'];
      $bindings[$uuidKey] = (string) $root['uuid'];
    }
    if ($clauses === []) {
      return [];
    }
    $anchorWhere = implode(' OR ', $clauses);
    // Split anchor bindings from recursive bindings: the wrapper's
    // collision detector treats identical key/value pairs across
    // CTEs as idempotent, so passing :max_depth in both wouldn't
    // throw — but keeping the split clean documents intent.
    $anchorBindings = $bindings;
    unset($anchorBindings[':max_depth']);

    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('reachable')
      ->columns('entity_type', 'uuid', 'depth')
      ->anchor(
        sprintf(
          'SELECT entity_type, uuid, 0 AS depth FROM {content_graph_entity} WHERE deleted = 0 AND (%s)',
          $anchorWhere,
        ),
        $anchorBindings,
      )
      ->recursive(
        'SELECT child.entity_type, child.uuid, parent.depth + 1
         FROM {content_graph_edge} edge
         INNER JOIN {content_graph_entity} child
           ON edge.target_entity_type = child.entity_type
          AND edge.target_uuid = child.uuid
         INNER JOIN reachable parent
           ON edge.source_entity_type = parent.entity_type
          AND edge.source_uuid = parent.uuid
         WHERE child.deleted = 0
           AND edge.target_uuid IS NOT NULL
           AND parent.depth < :max_depth',
        [':max_depth' => $maxDepth],
      );
    // Outer SELECT dedupes (entity_type, uuid) to MIN(depth) — UNION
    // ALL inside the recursion produces duplicates when an entity is
    // reachable via multiple paths.
    $query->select(
      'SELECT entity_type, uuid, MIN(depth) AS depth
       FROM reachable
       GROUP BY entity_type, uuid
       ORDER BY MIN(depth), entity_type, uuid',
    );

    $rows = $query->execute($this->database->connection());
    return array_values(array_map(
      static fn (array $row): array => [
        'entity_type' => (string) $row['entity_type'],
        'uuid' => (string) $row['uuid'],
        'depth' => (int) $row['depth'],
      ],
      $rows,
    ));
  }

  /**
   * {@inheritdoc}
   */
  public function reachableFromTypes(array $entityTypes, int $maxDepth = 50): array {
    if ($entityTypes === []) {
      return [];
    }
    // Anchor every entity of the requested types via a single
    // `entity_type IN (...)` clause. Bounded placeholder count regardless
    // of how many entities live on the projection — important for
    // typed bulk exports against sites with tens of thousands of nodes.
    $anchorBindings = [];
    $typeKeys = [];
    foreach (array_values($entityTypes) as $index => $type) {
      $key = sprintf(':root_type_%d', $index);
      $typeKeys[] = $key;
      $anchorBindings[$key] = (string) $type;
    }
    $anchorWhere = sprintf('entity_type IN (%s)', implode(', ', $typeKeys));

    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('reachable')
      ->columns('entity_type', 'uuid', 'depth')
      ->anchor(
        sprintf(
          'SELECT entity_type, uuid, 0 AS depth FROM {content_graph_entity} WHERE deleted = 0 AND %s',
          $anchorWhere,
        ),
        $anchorBindings,
      )
      ->recursive(
        'SELECT child.entity_type, child.uuid, parent.depth + 1
         FROM {content_graph_edge} edge
         INNER JOIN {content_graph_entity} child
           ON edge.target_entity_type = child.entity_type
          AND edge.target_uuid = child.uuid
         INNER JOIN reachable parent
           ON edge.source_entity_type = parent.entity_type
          AND edge.source_uuid = parent.uuid
         WHERE child.deleted = 0
           AND edge.target_uuid IS NOT NULL
           AND parent.depth < :max_depth',
        [':max_depth' => $maxDepth],
      );
    $query->select(
      'SELECT entity_type, uuid, MIN(depth) AS depth
       FROM reachable
       GROUP BY entity_type, uuid
       ORDER BY MIN(depth), entity_type, uuid',
    );

    $rows = $query->execute($this->database->connection());
    return array_values(array_map(
      static fn (array $row): array => [
        'entity_type' => (string) $row['entity_type'],
        'uuid' => (string) $row['uuid'],
        'depth' => (int) $row['depth'],
      ],
      $rows,
    ));
  }

  /**
   * {@inheritdoc}
   */
  public function clusterFor(string $entityType, string $uuid, int $maxDepth = 50): array {
    return $this->reachableEntities(
      [['entity_type' => $entityType, 'uuid' => $uuid]],
      $maxDepth,
    );
  }

  /**
   * Walks outgoing edges from one entity revision.
   *
   * @param string $entity_type
   *   The entity type ID to visit.
   * @param string $uuid
   *   The entity UUID to visit.
   * @param string|null $revision_id
   *   The requested revision ID, or NULL to use the default graph revision.
   * @param string|null $langcode
   *   The requested language code, or NULL to use the first matching graph
   *   revision language.
   * @param int $depth
   *   The current traversal depth.
   * @param int $maxDepth
   *   The maximum traversal depth.
   * @param array $path
   *   The visited key path leading to this entity.
   * @param array $stack
   *   The active recursion stack keyed by graph key.
   * @param array $visited
   *   The completed visited set keyed by graph key.
   * @param array $entities
   *   Accumulated entity result rows keyed by graph key.
   * @param array $edges
   *   Accumulated edge result rows keyed by edge key.
   * @param array $missing
   *   Accumulated missing dependency rows.
   * @param array $cycles
   *   Accumulated cycle rows.
   * @param bool $required
   *   Whether the edge that reached this node came from a required field.
   *   Roots are required by definition. Carried so the planner can block
   *   on a required dependency it cannot resolve while merely reporting an
   *   optional one, since an optional reference to something absent
   *   everywhere is already dangling on the source and Drupal tolerates it.
   */
  private function walk(
    string $entity_type,
    string $uuid,
    ?string $revision_id,
    ?string $langcode,
    int $depth,
    int $maxDepth,
    array $path,
    array &$stack,
    array &$visited,
    array &$entities,
    array &$edges,
    array &$missing,
    array &$cycles,
    bool $required = TRUE,
  ): void {
    $revision = $this->resolveRevision($entity_type, $uuid, $revision_id, $langcode);
    $resolved_revision_id = $revision['revision_id'] ?? $revision_id;
    $resolved_langcode = $revision['langcode'] ?? $langcode;
    $key = $this->key($entity_type, $uuid, $resolved_revision_id, $resolved_langcode);
    if (isset($stack[$key])) {
      $cycles[$key] = ['path' => [...$path, $key]];
      return;
    }
    if (isset($visited[$key]) || $depth > $maxDepth) {
      return;
    }

    $row = $this->entity($entity_type, $uuid);
    if (!$row || (int) $row['deleted'] === 1) {
      $missing[$key] = [
        'target_entity_type' => $entity_type,
        'target_uuid' => $uuid,
        'revision_id' => $resolved_revision_id,
        'langcode' => $resolved_langcode,
        'path' => [...$path, $key],
        'reason' => $row ? 'deleted' : 'missing',
        // Whether the edge that reached here came from a required field.
        // The planner blocks on a required dependency and only reports an
        // optional one, because an optional reference to something absent
        // everywhere is already dangling on the source and Drupal
        // tolerates it.
        'required' => $required,
      ];
      return;
    }
    if ($revision_id !== NULL && !$revision) {
      $missing[$key] = [
        'target_entity_type' => $entity_type,
        'target_uuid' => $uuid,
        'revision_id' => $revision_id,
        'langcode' => $langcode,
        'path' => [...$path, $key],
        'reason' => 'missing_revision',
        'required' => $required,
      ];
      return;
    }

    $visited[$key] = TRUE;
    $stack[$key] = TRUE;
    $entities[$key] = $this->entitySummary($row, $revision);

    foreach ($this->outgoingEdges($entity_type, $uuid, $resolved_revision_id, $resolved_langcode) as $edge) {
      $edge_key = implode(
            ':', [
              $edge['source_entity_type'],
              $edge['source_uuid'],
              $edge['field_name'],
              $edge['delta'],
              $edge['target_entity_type'],
              $edge['target_uuid'] ?? $edge['target_id'] ?? '',
            ]
        );
      $edges[$edge_key] = $edge;
      if (empty($edge['target_uuid'])) {
        $missing[$edge_key] = [
          'target_entity_type' => $edge['target_entity_type'],
          'target_id' => $edge['target_id'],
          'target_revision_id' => $edge['target_revision_id'],
          'path' => [...$path, $key],
          'reason' => 'unresolved_uuid',
        ];
        continue;
      }
      $this->walk(
        $edge['target_entity_type'],
        $edge['target_uuid'],
        $edge['target_revision_id'],
        NULL,
        $depth + 1,
        $maxDepth,
        [...$path, $key],
        $stack,
        $visited,
        $entities,
        $edges,
        $missing,
        $cycles,
        (bool) ($edge['required'] ?? TRUE)
      );
    }

    unset($stack[$key]);
  }

  /**
   * Loads a canonical graph entity row.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $uuid
   *   The entity UUID.
   *
   * @return array|null
   *   The graph entity row, or NULL when it is missing.
   */
  private function entity(string $entity_type, string $uuid): ?array {
    $rows = $this->database->rows(
          'content_graph_entity', [
            'entity_type' => $entity_type,
            'uuid' => $uuid,
          ]
      );
    return $rows[0] ?? NULL;
  }

  /**
   * Loads outgoing edges for a source entity revision.
   *
   * @param string $entity_type
   *   The source entity type ID.
   * @param string $uuid
   *   The source entity UUID.
   * @param string|null $revision_id
   *   The source revision ID, or NULL for non-revisionable sources.
   * @param string|null $langcode
   *   The source language code, or NULL when language is not constrained.
   *
   * @return array
   *   Matching edge rows sorted for deterministic traversal.
   */
  private function outgoingEdges(string $entity_type, string $uuid, ?string $revision_id, ?string $langcode): array {
    $conditions = [
      'source_entity_type' => $entity_type,
      'source_uuid' => $uuid,
    ];
    if ($revision_id !== NULL && $revision_id !== '') {
      $conditions['source_revision_id'] = $revision_id;
    }
    if ($langcode !== NULL) {
      $conditions['source_langcode'] = $langcode;
    }
    return $this->database->rows(
      'content_graph_edge',
      $conditions,
      [
        'field_name' => 'ASC',
        'delta' => 'ASC',
        'target_entity_type' => 'ASC',
      ]
      );
  }

  /**
   * Builds the public entity row returned by traversal.
   *
   * @param array $row
   *   The canonical content_graph_entity row.
   * @param array|null $revision
   *   The resolved content_graph_revision row, if available.
   *
   * @return array
   *   The traversal entity summary.
   */
  private function entitySummary(array $row, ?array $revision): array {
    return [
      'entity_type' => $row['entity_type'],
      'bundle' => $row['bundle'],
      'uuid' => $row['uuid'],
      'drupal_id' => $row['drupal_id'],
      'revision_id' => $revision['revision_id'] ?? NULL,
      'langcode' => $row['langcode'],
      'label' => $row['label'],
      'content_hash' => $row['content_hash'],
      'deleted' => (int) $row['deleted'],
      // Reported alongside, never instead: a trashed entity is still
      // reachable and still packageable, so consumers that want to know it
      // is in the bin have to be told rather than shown an absence.
      'trashed' => (int) ($row['trashed'] ?? 0),
    ];
  }

  /**
   * Sorts root selectors for deterministic traversal.
   *
   * @param array $roots
   *   Root selectors supplied to dependencyClosure().
   *
   * @return array
   *   The sorted root selectors.
   */
  private function sortedRoots(array $roots): array {
    usort(
      $roots,
      fn (array $a, array $b): int => $this->key(
        $a['entity_type'],
        $a['uuid'],
        $a['revision_id'] ?? NULL,
        $a['langcode'] ?? NULL,
      ) <=> $this->key(
        $b['entity_type'],
        $b['uuid'],
        $b['revision_id'] ?? NULL,
        $b['langcode'] ?? NULL,
      )
    );
    return $roots;
  }

  /**
   * Builds a stable traversal key.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $uuid
   *   The entity UUID.
   * @param string|null $revision_id
   *   The revision ID, or NULL when not revision-specific.
   * @param string|null $langcode
   *   The language code, or NULL when not language-specific.
   *
   * @return string
   *   The traversal key.
   */
  private function key(string $entity_type, string $uuid, ?string $revision_id = NULL, ?string $langcode = NULL): string {
    return implode(':', array_filter([$entity_type, $uuid, $revision_id, $langcode], static fn (?string $value): bool => $value !== NULL && $value !== ''));
  }

  /**
   * Resolves the requested or default revision row.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $uuid
   *   The entity UUID.
   * @param string|null $revision_id
   *   The requested revision ID, or NULL to use the default revision.
   * @param string|null $langcode
   *   The requested language code, or NULL for any language.
   *
   * @return array|null
   *   The resolved graph revision row, or NULL when none exists.
   */
  private function resolveRevision(string $entity_type, string $uuid, ?string $revision_id, ?string $langcode): ?array {
    $conditions = [
      'entity_type' => $entity_type,
      'uuid' => $uuid,
    ];
    if ($revision_id !== NULL) {
      $conditions['revision_id'] = $revision_id;
    }
    else {
      $conditions['default_revision'] = 1;
    }
    if ($langcode !== NULL) {
      $conditions['langcode'] = $langcode;
    }
    $rows = $this->database->rows('content_graph_revision', $conditions, [
      'langcode' => 'ASC',
      'revision_id' => 'DESC',
    ]);
    return $rows[0] ?? NULL;
  }

}
