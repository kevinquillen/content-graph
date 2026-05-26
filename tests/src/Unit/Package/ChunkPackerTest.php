<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Package;

use Drupal\content_graph\Package\Chunk;
use Drupal\content_graph\Package\ChunkPacker;
use Drupal\content_graph\Package\RootCluster;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the cluster-aware ChunkPacker.
 *
 * Asserts the soft-cap behavior, self-containment, shared-cluster
 * deduplication, deterministic output, and the oversized-cluster
 * flag. The packer is a pure function so these tests run without
 * Drupal bootstrap.
 */
#[Group('content_graph')]
final class ChunkPackerTest extends TestCase {

  /**
   * Empty input → empty output.
   */
  public function testEmptyInputProducesNoChunks(): void {
    $packer = new ChunkPacker();
    $this->assertSame([], $packer->pack([], 500));
  }

  /**
   * Invalid chunk size raises a typed error so the bug surfaces at
   * the caller rather than later.
   */
  public function testZeroChunkSizeThrows(): void {
    $packer = new ChunkPacker();
    $this->expectException(\InvalidArgumentException::class);
    $packer->pack([], 0);
  }

  /**
   * Single small cluster → single chunk, well under cap.
   */
  public function testSingleSmallClusterFitsInOneChunk(): void {
    $packer = new ChunkPacker();
    $cluster = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'root-1'],
      ['node:root-1', 'user:author-a', 'taxonomy_term:tag-x'],
    );

    $chunks = $packer->pack([$cluster], 100);

    $this->assertCount(1, $chunks);
    $this->assertSame(3, $chunks[0]->size());
    $this->assertFalse($chunks[0]->oversized);
    $this->assertSame(
      [['entity_type' => 'node', 'uuid' => 'root-1']],
      $chunks[0]->rootSelectors,
    );
  }

  /**
   * Two clusters that share a dependency dedupe across the same chunk.
   */
  public function testSharedDependencyIsDedupedInOneChunk(): void {
    $packer = new ChunkPacker();
    $a = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'a'],
      ['node:a', 'user:shared-author'],
    );
    $b = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'b'],
      ['node:b', 'user:shared-author'],
    );

    $chunks = $packer->pack([$a, $b], 100);

    $this->assertCount(1, $chunks);
    // 3 unique entities: node:a, node:b, user:shared-author.
    $this->assertSame(3, $chunks[0]->size());
    $this->assertSame(
      ['node:a', 'user:shared-author', 'node:b'],
      $chunks[0]->entityKeys,
    );
  }

  /**
   * Two clusters that together would exceed the cap go in separate
   * chunks. Each chunk is self-contained — shared dependencies
   * appear in both chunks (small duplication cost, idempotent
   * at apply time).
   */
  public function testOverflowSplitsIntoSeparateChunks(): void {
    $packer = new ChunkPacker();
    $a = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'a'],
      ['node:a', 'node:a-child-1', 'node:a-child-2'],
    );
    $b = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'b'],
      ['node:b', 'node:b-child-1', 'node:b-child-2'],
    );

    // Cap 4: a alone is 3, b alone is 3 → can't fit together (would be 6).
    $chunks = $packer->pack([$a, $b], 4);

    $this->assertCount(2, $chunks);
    $this->assertSame(3, $chunks[0]->size());
    $this->assertSame(3, $chunks[1]->size());
    $this->assertSame(['node:a', 'node:a-child-1', 'node:a-child-2'], $chunks[0]->entityKeys);
    $this->assertSame(['node:b', 'node:b-child-1', 'node:b-child-2'], $chunks[1]->entityKeys);
    $this->assertFalse($chunks[0]->oversized);
    $this->assertFalse($chunks[1]->oversized);
  }

  /**
   * A cluster larger than the cap ships intact in an oversized chunk —
   * data fidelity beats chunk-size adherence.
   */
  public function testClusterLargerThanCapShipsOversized(): void {
    $packer = new ChunkPacker();
    $huge = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'huge'],
      array_map(fn ($i) => "node:huge-$i", range(0, 9)),
    );

    $chunks = $packer->pack([$huge], 3);

    $this->assertCount(1, $chunks);
    $this->assertSame(10, $chunks[0]->size(), 'Oversized cluster ships intact.');
    $this->assertTrue($chunks[0]->oversized, 'Oversized flag set.');
  }

  /**
   * Oversized cluster after some small clusters: the in-flight chunk
   * closes cleanly, the oversized cluster gets its own chunk, and
   * subsequent small clusters can keep packing.
   */
  public function testOversizedClusterClosesInFlightChunkAndStartsFresh(): void {
    $packer = new ChunkPacker();
    $small1 = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 's1'],
      ['node:s1'],
    );
    $huge = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'huge'],
      array_map(fn ($i) => "node:huge-$i", range(0, 9)),
    );
    $small2 = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 's2'],
      ['node:s2'],
    );

    $chunks = $packer->pack([$small1, $huge, $small2], 3);

    $this->assertCount(3, $chunks);
    // First chunk: just the small one (the huge cluster wouldn't fit).
    $this->assertSame(['node:s1'], $chunks[0]->entityKeys);
    $this->assertFalse($chunks[0]->oversized);
    // Second: the oversized cluster on its own.
    $this->assertSame(10, $chunks[1]->size());
    $this->assertTrue($chunks[1]->oversized);
    // Third: s2 alone (which would've fit before the oversized chunk;
    // the packer doesn't rewind, which is the documented behavior).
    $this->assertSame(['node:s2'], $chunks[2]->entityKeys);
  }

  /**
   * Multiple clusters packing into one chunk: contents preserve
   * insertion order, root selectors track all contributing roots.
   */
  public function testMultipleClustersPackingPreservesOrder(): void {
    $packer = new ChunkPacker();
    $a = new RootCluster(['entity_type' => 'node', 'uuid' => 'a'], ['node:a', 'user:u1']);
    $b = new RootCluster(['entity_type' => 'node', 'uuid' => 'b'], ['node:b']);
    $c = new RootCluster(['entity_type' => 'node', 'uuid' => 'c'], ['node:c', 'user:u1']);

    $chunks = $packer->pack([$a, $b, $c], 100);

    $this->assertCount(1, $chunks);
    // user:u1 appears once even though both a and c reference it.
    // Insertion order: a's contents (node:a, user:u1), then b's
    // (node:b), then c's net contribution (node:c only).
    $this->assertSame(
      ['node:a', 'user:u1', 'node:b', 'node:c'],
      $chunks[0]->entityKeys,
    );
    $this->assertSame(
      [
        ['entity_type' => 'node', 'uuid' => 'a'],
        ['entity_type' => 'node', 'uuid' => 'b'],
        ['entity_type' => 'node', 'uuid' => 'c'],
      ],
      $chunks[0]->rootSelectors,
    );
  }

  /**
   * Regression: when a cluster causes overflow into a new chunk, the
   * NEW chunk gets the cluster's FULL contents — even keys that
   * happened to also exist in the now-closed chunk. Self-containment
   * is what makes chunks individually applyable; deduplication is
   * only within a single chunk, never across chunks.
   */
  public function testOverflowChunkCarriesFullClusterIncludingSharedDependency(): void {
    $packer = new ChunkPacker();
    $a = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'a'],
      ['node:a', 'node:a-child', 'user:shared'],
    );
    $b = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'b'],
      ['node:b', 'node:b-child', 'user:shared'],
    );

    // Cap 3: a fits exactly. b's additions vs. a (excluding shared)
    // would be 2 (node:b, node:b-child), but adding to chunk 1
    // would push it to 5 entities. So chunk 1 closes with a's
    // contents and chunk 2 opens with b's FULL cluster.
    $chunks = $packer->pack([$a, $b], 3);

    $this->assertCount(2, $chunks);
    $this->assertSame(['node:a', 'node:a-child', 'user:shared'], $chunks[0]->entityKeys);
    $this->assertSame(
      ['node:b', 'node:b-child', 'user:shared'],
      $chunks[1]->entityKeys,
      'New chunk after overflow ships the full cluster, including shared deps.',
    );
  }

  /**
   * Deterministic output: same inputs → same chunks.
   */
  public function testDeterministicOutput(): void {
    $packer = new ChunkPacker();
    $clusters = [
      new RootCluster(['entity_type' => 'node', 'uuid' => 'a'], ['node:a', 'user:u1']),
      new RootCluster(['entity_type' => 'node', 'uuid' => 'b'], ['node:b', 'user:u1']),
    ];

    $first = $packer->pack($clusters, 100);
    $second = $packer->pack($clusters, 100);

    $this->assertEquals($first, $second);
  }

  /**
   * Chunk-size exactly at the cluster size: fits, not oversized.
   */
  public function testClusterExactlyAtCapFits(): void {
    $packer = new ChunkPacker();
    $cluster = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'exact'],
      ['node:exact', 'user:u1', 'taxonomy_term:t1'],
    );

    $chunks = $packer->pack([$cluster], 3);

    $this->assertCount(1, $chunks);
    $this->assertSame(3, $chunks[0]->size());
    $this->assertFalse($chunks[0]->oversized);
  }

  /**
   * A second oversized cluster gets its own chunk too — each gets
   * the oversized flag independently.
   */
  public function testTwoOversizedClustersEachGetTheirOwnChunk(): void {
    $packer = new ChunkPacker();
    $big1 = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'big-1'],
      array_map(fn ($i) => "node:big1-$i", range(0, 4)),
    );
    $big2 = new RootCluster(
      ['entity_type' => 'node', 'uuid' => 'big-2'],
      array_map(fn ($i) => "node:big2-$i", range(0, 4)),
    );

    $chunks = $packer->pack([$big1, $big2], 3);

    $this->assertCount(2, $chunks);
    $this->assertTrue($chunks[0]->oversized);
    $this->assertTrue($chunks[1]->oversized);
    $this->assertSame(5, $chunks[0]->size());
    $this->assertSame(5, $chunks[1]->size());
  }

}
