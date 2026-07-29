<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Immutable pair of (root selector, computed outgoing closure).
 *
 * Produced by GraphTraversal::clusterFor() or its equivalent, then
 * fed to ChunkPacker. Keeping the root selector alongside the
 * cluster lets the packer emit per-chunk manifest entries that
 * trace each chunk back to the entities the operator selected.
 */
final readonly class RootCluster {

  /**
   * Constructs a RootCluster.
   *
   * @param array{entity_type: string, uuid: string} $root
   *   The root selector that drove this cluster.
   * @param list<string> $entityKeys
   *   The cluster's entities, encoded as "{entity_type}:{uuid}".
   *   The root itself is included.
   */
  public function __construct(
    public array $root,
    public array $entityKeys,
  ) {
  }

  /**
   * Convenience builder from a reachableEntities()-shaped result.
   *
   * @param array{entity_type: string, uuid: string} $root
   *   The root selector for the cluster.
   * @param list<array{entity_type: string, uuid: string, depth?: int}> $reachable
   *   Reachable entity rows to fold into cluster keys.
   */
  public static function fromReachable(array $root, array $reachable): self {
    $keys = [];
    foreach ($reachable as $row) {
      $keys[] = $row['entity_type'] . ':' . $row['uuid'];
    }
    return new self($root, array_values(array_unique($keys)));
  }

  /**
   * Convenience: size of the cluster.
   */
  public function size(): int {
    return count($this->entityKeys);
  }

}
