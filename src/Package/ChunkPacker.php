<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Best-fit-decreasing greedy packer for cluster-aware chunked exports.
 *
 * The contract this packer enforces:
 *
 * - **Data fidelity beats chunk-size adherence.** When grouping an
 *   entity with its outgoing-closure cluster would push a chunk
 *   over the configured size, the chunk goes over the size. Better
 *   one oversized chunk than two broken ones with cross-chunk
 *   references the importer can't resolve.
 * - **Self-contained chunks.** Each chunk carries every entity its
 *   contents depend on (because clusters are outgoing-closure-
 *   complete). Operators apply chunks in any order, in parallel
 *   if they like — no apply-sequence enforcement layer needed.
 * - **Deterministic output.** Given identical inputs, the packer
 *   produces identical chunks. Useful for diffing exports across
 *   time and for snapshot-style tests.
 *
 * Algorithm (best-fit-decreasing-style greedy):
 *
 *   for cluster in input order:
 *     additions = cluster − current_chunk_contents
 *     if current_chunk + additions fits the cap:
 *       add to current chunk
 *       continue
 *     if current chunk is empty:
 *       # cluster alone exceeds the cap; cluster wins
 *       add to current chunk, flag oversized, close, start fresh
 *       continue
 *     close current chunk, start a new one, add this cluster
 *
 * Pure function — no I/O, no entity loads, no DB access. Inputs are
 * already-computed RootCluster value objects; outputs are Chunk
 * value objects. Run in isolation in unit tests; no Drupal
 * bootstrap needed.
 */
final class ChunkPacker {

  /**
   * Packs a sequence of clusters into one or more chunks.
   *
   * @param list<RootCluster> $clusters
   *   Already-computed root+cluster pairs, in the order they should
   *   be considered. The caller is responsible for ordering (typically
   *   topologically descending — hosts before leaves — so the bigger
   *   clusters come up first and the packer can absorb tiny ones
   *   alongside them).
   * @param int $chunkSize
   *   Soft cap on entities per chunk. A single cluster larger than
   *   this still ships in one chunk; only multi-cluster packing
   *   respects the cap.
   *
   * @return list<Chunk>
   *   The packed chunks in deterministic order.
   */
  public function pack(array $clusters, int $chunkSize): array {
    if ($chunkSize < 1) {
      throw new \InvalidArgumentException(sprintf(
        'ChunkPacker chunk size must be >= 1, got %d.',
        $chunkSize,
      ));
    }

    $chunks = [];
    // Working state for the chunk currently being filled.
    // Map "type:uuid" => true.
    $contents = [];
    // list<string> preserving insertion order.
    $orderedKeys = [];
    // list<array{entity_type, uuid}>.
    $rootSelectors = [];
    $oversized = FALSE;

    foreach ($clusters as $cluster) {
      $additions = [];
      foreach ($cluster->entityKeys as $key) {
        if (!isset($contents[$key])) {
          $additions[] = $key;
        }
      }
      $futureSize = count($orderedKeys) + count($additions);

      if ($futureSize <= $chunkSize) {
        // Fits — pack it in.
        foreach ($additions as $key) {
          $contents[$key] = TRUE;
          $orderedKeys[] = $key;
        }
        $rootSelectors[] = $cluster->root;
        continue;
      }

      if ($orderedKeys === []) {
        // Current chunk is empty AND this single cluster is bigger
        // than the cap. The cluster wins — ship it intact as an
        // oversized chunk. Operator sees a warning via the report.
        foreach ($additions as $key) {
          $contents[$key] = TRUE;
          $orderedKeys[] = $key;
        }
        $rootSelectors[] = $cluster->root;
        $oversized = TRUE;
        $chunks[] = new Chunk($orderedKeys, $rootSelectors, $oversized);
        $contents = [];
        $orderedKeys = [];
        $rootSelectors = [];
        $oversized = FALSE;
        continue;
      }

      // Current chunk has stuff but adding this cluster would
      // overflow the cap. Close the current chunk and start a
      // new one with this cluster's FULL contents (not just the
      // additions vs. the OLD chunk — the new chunk is empty so
      // every entity in the cluster goes in, including any that
      // happened to overlap with the now-closed chunk's contents).
      $chunks[] = new Chunk($orderedKeys, $rootSelectors, $oversized);
      $contents = [];
      $orderedKeys = [];
      $rootSelectors = [];
      $oversized = FALSE;
      foreach ($cluster->entityKeys as $key) {
        $contents[$key] = TRUE;
        $orderedKeys[] = $key;
      }
      $rootSelectors[] = $cluster->root;
      // If the cluster on its own already exceeds the cap, mark
      // oversized — same rule as the empty-chunk branch.
      if (count($orderedKeys) > $chunkSize) {
        $oversized = TRUE;
        $chunks[] = new Chunk($orderedKeys, $rootSelectors, $oversized);
        $contents = [];
        $orderedKeys = [];
        $rootSelectors = [];
        $oversized = FALSE;
      }
    }

    if ($orderedKeys !== []) {
      $chunks[] = new Chunk($orderedKeys, $rootSelectors, $oversized);
    }

    return $chunks;
  }

}
