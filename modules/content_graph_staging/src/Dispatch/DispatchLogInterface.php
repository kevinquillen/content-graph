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
   * @param \Drupal\content_graph_staging\Dispatch\DispatchResult $result
   *   The outcome of the dispatch to persist.
   * @param int $userId
   *   The account id that initiated the dispatch.
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The roots the dispatcher was called with. Persisted so the
   *   admin retry path can re-dispatch without re-collecting them.
   * @param string|null $note
   *   Optional operator note forwarded to the remote import job.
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
   *   The dispatch row as an associative array, or NULL if not found.
   */
  public function load(int $id): ?array;

  /**
   * Returns the most-recent N dispatch rows for admin display.
   *
   * @return list<array<string, mixed>>
   *   The most-recent dispatch rows, newest first.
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
