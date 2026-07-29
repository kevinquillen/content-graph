<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for GraphTraversal::reachableEntities().
 *
 * Exercises the recursive Common Table Expression-backed lightweight
 * closure walker against real content_graph_entity + content_graph_edge
 * rows. Verifies depth tracking, deduplication across multiple paths,
 * the depth cap, and tombstone filtering.
 *
 * Uses raw INSERTs into the projection tables rather than going
 * through entity hooks so we control the graph shape exactly without
 * the indexer's revision/asset machinery in the picture.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphTraversalReachableEntitiesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
      'content_graph_layout_cache',
    ]);
  }

  /**
   * Empty roots → empty result. No SQL gets run.
   */
  public function testEmptyRootsReturnsEmpty(): void {
    $result = $this->container
      ->get('content_graph.traversal')
      ->reachableEntities([]);
    $this->assertSame([], $result);
  }

  /**
   * Single root reaches everything downstream up to max_depth.
   *
   * Topology:
   *   root → child_a → grandchild_a
   *        → child_b → grandchild_b.
   */
  public function testSingleRootReachesDownstream(): void {
    $this->insertEntity('node', 'root-uuid');
    $this->insertEntity('node', 'child-a');
    $this->insertEntity('node', 'child-b');
    $this->insertEntity('node', 'grandchild-a');
    $this->insertEntity('node', 'grandchild-b');
    $this->insertEdge('node', 'root-uuid', 'node', 'child-a', 'field_refs', 0);
    $this->insertEdge('node', 'root-uuid', 'node', 'child-b', 'field_refs', 1);
    $this->insertEdge('node', 'child-a', 'node', 'grandchild-a', 'field_refs', 0);
    $this->insertEdge('node', 'child-b', 'node', 'grandchild-b', 'field_refs', 0);

    $result = $this->container
      ->get('content_graph.traversal')
      ->reachableEntities([['entity_type' => 'node', 'uuid' => 'root-uuid']]);

    $this->assertSame([
      ['entity_type' => 'node', 'uuid' => 'root-uuid', 'depth' => 0],
      ['entity_type' => 'node', 'uuid' => 'child-a', 'depth' => 1],
      ['entity_type' => 'node', 'uuid' => 'child-b', 'depth' => 1],
      ['entity_type' => 'node', 'uuid' => 'grandchild-a', 'depth' => 2],
      ['entity_type' => 'node', 'uuid' => 'grandchild-b', 'depth' => 2],
    ], $result);
  }

  /**
   * Multiple paths to the same target are deduplicated; shortest depth wins.
   *
   * Topology:
   *   root → a → shared
   *        → b → shared
   *   (shared reachable via two paths, both depth 2)
   */
  public function testMultiplePathsAreDeduplicatedToShortestDepth(): void {
    $this->insertEntity('node', 'root-uuid');
    $this->insertEntity('node', 'a-uuid');
    $this->insertEntity('node', 'b-uuid');
    $this->insertEntity('node', 'shared-uuid');
    $this->insertEdge('node', 'root-uuid', 'node', 'a-uuid', 'field_a', 0);
    $this->insertEdge('node', 'root-uuid', 'node', 'b-uuid', 'field_b', 0);
    $this->insertEdge('node', 'a-uuid', 'node', 'shared-uuid', 'field_target', 0);
    $this->insertEdge('node', 'b-uuid', 'node', 'shared-uuid', 'field_target', 0);

    $result = $this->container
      ->get('content_graph.traversal')
      ->reachableEntities([['entity_type' => 'node', 'uuid' => 'root-uuid']]);

    $uuids = array_column($result, 'uuid');
    $this->assertSame(
      ['root-uuid', 'a-uuid', 'b-uuid', 'shared-uuid'],
      $uuids,
      'Shared target appears exactly once.',
    );
    $shared = array_values(array_filter(
      $result,
      static fn ($row) => $row['uuid'] === 'shared-uuid',
    ));
    $this->assertSame(2, $shared[0]['depth'], 'Shared target carries its shortest depth.');
  }

  /**
   * Depth cap prevents the walk from going further than requested.
   */
  public function testDepthCapStopsWalking(): void {
    $this->insertEntity('node', 'level-0');
    $this->insertEntity('node', 'level-1');
    $this->insertEntity('node', 'level-2');
    $this->insertEntity('node', 'level-3');
    $this->insertEdge('node', 'level-0', 'node', 'level-1', 'r', 0);
    $this->insertEdge('node', 'level-1', 'node', 'level-2', 'r', 0);
    $this->insertEdge('node', 'level-2', 'node', 'level-3', 'r', 0);

    $result = $this->container
      ->get('content_graph.traversal')
      ->reachableEntities(
        [['entity_type' => 'node', 'uuid' => 'level-0']],
        1,
      );

    $this->assertSame(
      ['level-0', 'level-1'],
      array_column($result, 'uuid'),
      'Walk stops at depth 1.',
    );
  }

  /**
   * Multiple roots are walked together and their reachable sets unioned.
   *
   * Deduplication happens across roots in a single query.
   */
  public function testMultipleRootsAreWalkedTogether(): void {
    $this->insertEntity('node', 'root-a');
    $this->insertEntity('node', 'root-b');
    $this->insertEntity('node', 'child-a');
    $this->insertEntity('node', 'child-b');
    $this->insertEdge('node', 'root-a', 'node', 'child-a', 'r', 0);
    $this->insertEdge('node', 'root-b', 'node', 'child-b', 'r', 0);

    $result = $this->container
      ->get('content_graph.traversal')
      ->reachableEntities([
        ['entity_type' => 'node', 'uuid' => 'root-a'],
        ['entity_type' => 'node', 'uuid' => 'root-b'],
      ]);

    $this->assertSame(
      ['root-a', 'root-b', 'child-a', 'child-b'],
      array_column($result, 'uuid'),
    );
  }

  /**
   * Tombstoned entities (deleted=1) are excluded from the result.
   */
  public function testDeletedEntitiesAreExcluded(): void {
    $this->insertEntity('node', 'root-uuid');
    $this->insertEntity('node', 'live-child');
    $this->insertEntity('node', 'dead-child', deleted: TRUE);
    $this->insertEdge('node', 'root-uuid', 'node', 'live-child', 'r', 0);
    $this->insertEdge('node', 'root-uuid', 'node', 'dead-child', 'r', 1);

    $result = $this->container
      ->get('content_graph.traversal')
      ->reachableEntities([['entity_type' => 'node', 'uuid' => 'root-uuid']]);

    $this->assertSame(
      ['root-uuid', 'live-child'],
      array_column($result, 'uuid'),
      'Dead child filtered out by deleted=0 guard.',
    );
  }

  /**
   * Helper: insert a content_graph_entity row.
   */
  private function insertEntity(string $entityType, string $uuid, bool $deleted = FALSE): void {
    $this->container->get('content_graph.database')->upsert(
      'content_graph_entity',
      ['entity_type' => $entityType, 'uuid' => $uuid],
      [
        'drupal_id' => $uuid,
        'content_hash' => str_pad('h-' . $uuid, 64, '_'),
        'deleted' => $deleted ? 1 : 0,
        'created_at' => 1,
        'updated_at' => 1,
      ],
    );
  }

  /**
   * Helper: insert a content_graph_edge row.
   */
  private function insertEdge(
    string $sourceType,
    string $sourceUuid,
    string $targetType,
    string $targetUuid,
    string $field,
    int $delta,
  ): void {
    $this->container->get('database')->insert('content_graph_edge')->fields([
      'source_entity_type' => $sourceType,
      'source_uuid' => $sourceUuid,
      'target_entity_type' => $targetType,
      'target_uuid' => $targetUuid,
      'field_name' => $field,
      'field_type' => 'entity_reference',
      'delta' => $delta,
      'edge_kind' => 'entity_reference',
      'required' => 1,
      'created_at' => 1,
    ])->execute();
  }

}
