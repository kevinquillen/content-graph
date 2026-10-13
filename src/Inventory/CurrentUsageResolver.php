<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Works out which entities of a type current content actually uses.
 *
 * The projection keeps far more than is in use. Edges are recorded for
 * every indexed revision of a host, so a node with ten revisions points
 * at its paragraphs ten times, and a paragraph removed from its host, or
 * left behind by an old revision, keeps its row. Tombstoned and trashed
 * content keeps its rows too. Counting rows or edges therefore counted
 * history, not usage.
 *
 * Usage starts from hosts that are live (not tombstoned, not trashed) and
 * follows only their current revisions. Composite children nest, as
 * paragraphs do inside paragraphs, so the walk continues through the
 * exact child revision the parent points at, falling back to the child's
 * default revision when that revision's edges were not indexed.
 */
final readonly class CurrentUsageResolver {

  public function __construct(
    private Connection $connection,
  ) {
  }

  /**
   * Returns the used entities of a type and the places that use them.
   *
   * @param string $targetType
   *   The entity type to resolve, such as paragraph.
   * @param string|null $edgeKind
   *   Only follow edges of this kind, such as layout_inline_block.
   *
   * @return array<string, array<string, array{source_entity_type: string, field_name: string}>>
   *   Placements keyed by target UUID, then by a placement key that is the
   *   same across a host's translations, so a translated host counts once.
   *   Only live targets are included.
   */
  public function usedBy(string $targetType, ?string $edgeKind = NULL): array {
    $query = $this->connection->select('content_graph_edge', 'e')
      ->fields('e', [
        'source_entity_type',
        'source_uuid',
        'source_revision_id',
        'field_name',
        'target_uuid',
        'target_revision_id',
      ])
      ->condition('target_entity_type', $targetType)
      ->isNotNull('target_uuid');
    if ($edgeKind !== NULL) {
      $query->condition('edge_kind', $edgeKind);
    }
    $edges = $query->execute()->fetchAll(FetchAs::Associative);
    if ($edges === []) {
      return [];
    }

    $types = array_values(array_unique(array_merge(array_column($edges, 'source_entity_type'), [$targetType])));
    $live = $this->liveKeys($types);
    $defaults = $this->defaultRevisions($types);

    $bySource = [];
    foreach ($edges as $edge) {
      $bySource[$edge['source_entity_type'] . ':' . $edge['source_uuid']][] = $edge;
    }

    $used = [];
    $queue = [];
    foreach ($edges as $edge) {
      $source = $edge['source_entity_type'] . ':' . $edge['source_uuid'];
      if ($edge['source_entity_type'] === $targetType || !isset($live[$source])) {
        continue;
      }
      if (!$this->isCurrent($edge['source_revision_id'], $defaults[$source] ?? NULL)) {
        continue;
      }

      $this->record($edge, $targetType, $live, $used, $queue);
    }

    $visited = [];
    while ($queue !== []) {
      [$uuid, $revisionId] = array_shift($queue);
      $visitKey = $uuid . '|' . ($revisionId ?? '');
      if (isset($visited[$visitKey])) {
        continue;
      }
      $visited[$visitKey] = TRUE;

      $parent = $targetType . ':' . $uuid;
      foreach ($this->childEdges($bySource[$parent] ?? [], $revisionId, $defaults[$parent] ?? NULL) as $edge) {
        $this->record($edge, $targetType, $live, $used, $queue);
      }
    }

    return $used;
  }

  /**
   * Records a placement and queues the target for its own children.
   *
   * @param array<string, mixed> $edge
   *   The edge being followed.
   * @param string $targetType
   *   The entity type being resolved.
   * @param array<string, true> $live
   *   Keys of live entities.
   * @param array<string, array<string, array>> $used
   *   The placements found so far, added to.
   * @param list<array{0: string, 1: string|null}> $queue
   *   Targets still to descend into, added to.
   */
  private function record(array $edge, string $targetType, array $live, array &$used, array &$queue): void {
    $target = (string) $edge['target_uuid'];
    if (!isset($live[$targetType . ':' . $target])) {
      return;
    }

    $placement = $edge['source_entity_type'] . ':' . $edge['source_uuid'] . '|' . $edge['field_name'];
    $used[$target][$placement] = [
      'source_entity_type' => (string) $edge['source_entity_type'],
      'field_name' => (string) $edge['field_name'],
    ];

    $revision = (string) ($edge['target_revision_id'] ?? '');
    $queue[] = [$target, $revision === '' ? NULL : $revision];
  }

  /**
   * Picks the edges of the child revision a parent points at.
   *
   * @param list<array<string, mixed>> $edges
   *   Every edge whose source is the child.
   * @param string|null $revisionId
   *   The child revision the parent points at, if it records one.
   * @param array<string, true>|null $defaultRevisions
   *   The child's default revisions, or NULL when none are recorded.
   *
   * @return list<array<string, mixed>>
   *   The edges to follow.
   */
  private function childEdges(array $edges, ?string $revisionId, ?array $defaultRevisions): array {
    if ($revisionId !== NULL) {
      $exact = array_values(array_filter($edges, static fn (array $edge): bool => (string) $edge['source_revision_id'] === $revisionId));
      if ($exact !== []) {
        return $exact;
      }
    }

    return array_values(array_filter($edges, fn (array $edge): bool => $this->isCurrent($edge['source_revision_id'], $defaultRevisions)));
  }

  /**
   * Returns whether an edge comes from a current revision of its source.
   *
   * @param mixed $revisionId
   *   The edge's source revision ID.
   * @param array<string, true>|null $defaultRevisions
   *   The source's default revisions, or NULL when none are recorded.
   */
  private function isCurrent(mixed $revisionId, ?array $defaultRevisions): bool {
    $revisionId = (string) ($revisionId ?? '');

    // Non-revisionable sources, and sources whose revisions were never
    // recorded, only have the one state to be in.
    if ($revisionId === '' || $defaultRevisions === NULL) {
      return TRUE;
    }

    return isset($defaultRevisions[$revisionId]);
  }

  /**
   * Returns the keys of live entities of the given types.
   *
   * @param list<string> $types
   *   The entity types to look up.
   *
   * @return array<string, true>
   *   "entity_type:uuid" keys of entities that are neither tombstoned nor
   *   trashed.
   */
  private function liveKeys(array $types): array {
    $rows = $this->connection->select('content_graph_entity', 'e')
      ->fields('e', ['entity_type', 'uuid'])
      ->condition('entity_type', $types, 'IN')
      ->condition('deleted', 0)
      ->condition('trashed', 0)
      ->execute();

    $keys = [];
    foreach ($rows as $row) {
      $keys[$row->entity_type . ':' . $row->uuid] = TRUE;
    }

    return $keys;
  }

  /**
   * Returns the default revision IDs recorded for entities of the types.
   *
   * @param list<string> $types
   *   The entity types to look up.
   *
   * @return array<string, array<string, true>>
   *   Revision IDs keyed by "entity_type:uuid". Several when translations
   *   were recorded separately.
   */
  private function defaultRevisions(array $types): array {
    $rows = $this->connection->select('content_graph_revision', 'r')
      ->fields('r', ['entity_type', 'uuid', 'revision_id'])
      ->condition('entity_type', $types, 'IN')
      ->condition('default_revision', 1)
      ->execute();

    $defaults = [];
    foreach ($rows as $row) {
      if ((string) $row->revision_id !== '') {
        $defaults[$row->entity_type . ':' . $row->uuid][(string) $row->revision_id] = TRUE;
      }
    }

    return $defaults;
  }

}
