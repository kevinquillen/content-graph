<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the cluster-aware chunking contract.
 *
 * Goes beyond the basic chunked test by directly populating the
 * projection with a graph topology the old sequential-id chunker
 * would have mis-split, then verifying the cluster-aware chunker
 * keeps dependencies together so each chunk is self-contained.
 *
 * Raw projection inserts (not full Drupal entity hooks) — the test
 * is about the chunker's behavior over already-indexed graph rows,
 * not the indexer's behavior.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ClusterAwareChunkingTest extends KernelTestBase {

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
   * Ships a host and its dependencies together in the same chunk.
   *
   * Topology: two hosts each with two private dependencies, plus
   * one shared dependency. Total 7 entities. With a small chunk
   * cap, the OLD chunker would split hosts from their dependencies;
   * the NEW chunker keeps each host's cluster intact.
   *
   *   Host-A → dep-A1 → leaf-A1
   *          → shared-author
   *   host-B → dep-B1 → leaf-B1
   *          → shared-author.
   *
   * 7 entities total. Cap 4 → host-A's cluster (4 entities) fits
   * exactly in one chunk; host-B's cluster (4 entities, sharing
   * shared-author) goes in chunk 2 (also 4 entities with the
   * shared-author duplicated).
   */
  public function testHostAndDependenciesShipInSameChunk(): void {
    $entities = [
      'block_content:host-a',
      'block_content:dep-a1',
      'block_content:leaf-a1',
      'block_content:host-b',
      'block_content:dep-b1',
      'block_content:leaf-b1',
      'user:shared-author',
    ];
    foreach ($entities as $key) {
      [$type, $uuid] = explode(':', $key, 2);
      $this->insertEntity($type, $uuid);
    }
    $this->insertEdge('block_content', 'host-a', 'block_content', 'dep-a1');
    $this->insertEdge('block_content', 'dep-a1', 'block_content', 'leaf-a1');
    $this->insertEdge('block_content', 'host-a', 'user', 'shared-author');
    $this->insertEdge('block_content', 'host-b', 'block_content', 'dep-b1');
    $this->insertEdge('block_content', 'dep-b1', 'block_content', 'leaf-b1');
    $this->insertEdge('block_content', 'host-b', 'user', 'shared-author');

    $outputDir = sys_get_temp_dir() . '/cg-cluster-' . bin2hex(random_bytes(4));
    mkdir($outputDir);

    try {
      $result = $this->container
        ->get(ContentPackageBuilderInterface::class)
        ->buildChunked(outputDir: $outputDir, chunkSize: 4);

      // Two clusters, each ships in its own chunk. shared-author
      // ends up in both chunks (self-containment > deduplication).
      $this->assertCount(2, $result['chunks']);
      $this->assertSame(0, $result['totals']['oversized']);

      $chunkEntitiesByIndex = [];
      foreach ($result['chunks'] as $idx => $report) {
        $zip = new \ZipArchive();
        $zip->open(sprintf('%s/pkg-%04d.zip', $outputDir, $idx + 1));
        $graph = json_decode($zip->getFromName('graph.json'), TRUE);
        $keys = array_map(
          static fn ($e) => $e['entity_type'] . ':' . $e['uuid'],
          $graph['entities'],
        );
        sort($keys);
        $chunkEntitiesByIndex[$idx + 1] = $keys;
        $zip->close();
      }

      // Each chunk is self-contained: every host has its private
      // dependencies AND the shared author.
      foreach ($chunkEntitiesByIndex as $keys) {
        if (in_array('block_content:host-a', $keys, TRUE)) {
          $this->assertContains('block_content:dep-a1', $keys);
          $this->assertContains('block_content:leaf-a1', $keys);
          $this->assertContains('user:shared-author', $keys);
        }
        if (in_array('block_content:host-b', $keys, TRUE)) {
          $this->assertContains('block_content:dep-b1', $keys);
          $this->assertContains('block_content:leaf-b1', $keys);
          $this->assertContains('user:shared-author', $keys);
        }
      }
    } finally {
      foreach (glob($outputDir . '/*.zip') ?? [] as $f) {
        unlink($f);
      }
      if (is_dir($outputDir)) {
        rmdir($outputDir);
      }
    }
  }

  /**
   * Ships a cluster larger than the cap intact in an oversized chunk.
   *
   * The totals record the oversized count for operator visibility.
   */
  public function testOversizedClusterShipsIntactAndIsReported(): void {
    // One big host with 9 dependencies → cluster of 10 entities.
    $this->insertEntity('node', 'big-host');
    for ($i = 0; $i < 9; $i++) {
      $this->insertEntity('node', sprintf('dep-%d', $i));
      $this->insertEdge('node', 'big-host', 'node', sprintf('dep-%d', $i));
    }

    $outputDir = sys_get_temp_dir() . '/cg-oversized-' . bin2hex(random_bytes(4));
    mkdir($outputDir);

    try {
      $result = $this->container
        ->get(ContentPackageBuilderInterface::class)
        ->buildChunked(outputDir: $outputDir, chunkSize: 3);

      $this->assertCount(1, $result['chunks'], 'Oversized cluster ships in a single chunk.');
      $this->assertSame(1, $result['totals']['oversized']);

      $report = $result['chunks'][0];
      $this->assertNotEmpty(
        array_filter($report['warnings'], static fn ($w) => str_contains($w, 'exceeds the configured chunk-size')),
        'Operator gets a warning about the oversized chunk.',
      );

      $zip = new \ZipArchive();
      $zip->open(sprintf('%s/pkg-0001.zip', $outputDir));
      $graph = json_decode($zip->getFromName('graph.json'), TRUE);
      $this->assertTrue($graph['chunk_oversized']);
      $this->assertCount(10, $graph['entities']);
      $zip->close();
    } finally {
      foreach (glob($outputDir . '/*.zip') ?? [] as $f) {
        unlink($f);
      }
      if (is_dir($outputDir)) {
        rmdir($outputDir);
      }
    }
  }

  /**
   * Helper: insert a content_graph_entity row.
   */
  private function insertEntity(string $entityType, string $uuid): void {
    $this->container->get('content_graph.database')->upsert(
      'content_graph_entity',
      ['entity_type' => $entityType, 'uuid' => $uuid],
      [
        'drupal_id' => $uuid,
        'content_hash' => str_pad('h-' . $uuid, 64, '_'),
        'deleted' => 0,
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
  ): void {
    $this->container->get('database')->insert('content_graph_edge')->fields([
      'source_entity_type' => $sourceType,
      'source_uuid' => $sourceUuid,
      'target_entity_type' => $targetType,
      'target_uuid' => $targetUuid,
      'field_name' => 'field_test_ref',
      'field_type' => 'entity_reference',
      'delta' => 0,
      'edge_kind' => 'entity_reference',
      'required' => 1,
      'created_at' => 1,
    ])->execute();
  }

}
