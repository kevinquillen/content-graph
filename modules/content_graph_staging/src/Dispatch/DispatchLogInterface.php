<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

/**
 * Persists source-side dispatch attempts to a log table.
 *
 * Each row records one push attempt: who, where, what package, how
 * the remote responded. Used by the admin listing and by the
 * dispatcher's caller (bulk action / drush command).
 */
interface DispatchLogInterface {

  /**
   * Records one dispatch attempt.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The roots the dispatcher was called with. Persisted so the
   *   admin retry path can re-dispatch without re-collecting them.
   *
   * @return int
   *   The auto-increment id of the row written.
   */
  public function record(
    DispatchResult $result,
    int $userId,
    array $roots,
    ?string $note,
  ): int;

  /**
   * Loads one row by id, or NULL when missing.
   *
   * @return array<string, mixed>|null
   */
  public function load(int $id): ?array;

  /**
   * Returns the most-recent N dispatch rows for admin display.
   *
   * @return list<array<string, mixed>>
   */
  public function recent(int $limit = 50): array;

  /**
   * Deletes rows with `dispatched_at` strictly less than $cutoff.
   *
   * @return int
   *   Number of rows deleted.
   */
  public function purgeOlderThan(int $cutoff): int;

}
