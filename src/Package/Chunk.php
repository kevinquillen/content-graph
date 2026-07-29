<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Immutable description of one chunk the packer produced.
 *
 * Carries the entity keys that will be packaged in this chunk, the
 * root selectors that drove its contents (for the manifest), and a
 * flag noting whether the chunk had to exceed the configured soft
 * cap because a single cluster was bigger than the limit. Data
 * fidelity beats chunk-size adherence — oversized chunks ship
 * intact instead of getting split and breaking cross-cluster
 * references.
 */
final readonly class Chunk {

  /**
   * Constructs a Chunk.
   *
   * @param list<string> $entityKeys
   *   The chunk's entities as "{entity_type}:{uuid}" strings, in the
   *   order they were added (root cluster first, then any clusters
   *   appended while there was budget left).
   * @param list<array{entity_type: string, uuid: string}> $rootSelectors
   *   The roots whose clusters contributed to this chunk.
   * @param bool $oversized
   *   TRUE when the chunk's size exceeds the configured soft cap
   *   because at least one cluster alone was bigger than the cap.
   *   Drives operator warnings.
   */
  public function __construct(
    public array $entityKeys,
    public array $rootSelectors,
    public bool $oversized,
  ) {
  }

  /**
   * Returns the number of entities in the chunk.
   */
  public function size(): int {
    return count($this->entityKeys);
  }

}
