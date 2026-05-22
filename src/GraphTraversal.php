<?php

declare(strict_types=1);

namespace Drupal\content_graph;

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
        $cycles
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
