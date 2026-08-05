<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Trash;

/**
 * Pending Trash transitions collapsed to their current entity roots.
 */
final readonly class TrashChangeSet {

  /**
   * Constructs a pending change set.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   Current entity roots represented by pending transitions.
   * @param int $upperBound
   *   Highest outbox sequence represented by the set.
   * @param int $eventCount
   *   Number of raw transition events collapsed into the roots.
   */
  public function __construct(
    public array $roots,
    public int $upperBound,
    public int $eventCount,
  ) {
  }

}
