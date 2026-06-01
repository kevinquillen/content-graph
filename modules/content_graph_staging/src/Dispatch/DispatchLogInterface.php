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
   * @return int
   *   The auto-increment id of the row written.
   */
  public function record(
    DispatchResult $result,
    int $userId,
    int $rootCount,
    ?string $note,
  ): int;

  /**
   * Returns the most-recent N dispatch rows for admin display.
   *
   * @return list<array<string, mixed>>
   */
  public function recent(int $limit = 50): array;

}
