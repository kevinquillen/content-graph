<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Default DispatchLog backed by `content_graph_staging_dispatch`.
 */
final readonly class DispatchLog implements DispatchLogInterface {

  /**
   * Note column width matches `content_graph_staging_dispatch.note`.
   */
  private const NOTE_MAX_LENGTH = 512;

  public function __construct(
    private Connection $database,
    private TimeInterface $time,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function record(
    DispatchResult $result,
    int $userId,
    array $roots,
    ?string $note,
  ): int {
    return (int) $this->database->insert('content_graph_staging_dispatch')
      ->fields([
        'dispatched_at' => $this->time->getCurrentTime(),
        'dispatched_by_uid' => $userId,
        'destination_id' => $result->destinationId,
        'package_uuid' => $result->packageUuid,
        'remote_job_uuid' => $result->remoteJobUuid ?? '',
        'status_token' => $result->statusToken ?? '',
        'status_url' => $result->statusUrl ?? '',
        'status' => $result->isSuccess() ? 'sent' : 'failed',
        'bytes_uploaded' => $result->bytesUploaded,
        'root_count' => count($roots),
        'roots_json' => json_encode(array_values($roots), JSON_UNESCAPED_SLASHES),
        'note' => $this->sanitizeNote($note),
        'error' => $result->error,
      ])
      ->execute();
  }

  /**
   * Strips HTML tags and truncates to the DB column width.
   *
   * Mirrors `AsyncImportController::sanitizeNote()` on the receiver
   * end so the invariant holds across both sides: stored notes are
   * plain text, never markup. Admin render paths today rely on
   * Drupal's auto-escape (table cells, `@` placeholders in `t()`);
   * stripping on input is defense in depth so a future render-path
   * change to `#markup` can't introduce XSS through the note field.
   */
  private function sanitizeNote(?string $note): ?string {
    if ($note === NULL || $note === '') {
      return NULL;
    }
    $stripped = strip_tags($note);
    if ($stripped === '') {
      return NULL;
    }
    return mb_substr($stripped, 0, self::NOTE_MAX_LENGTH);
  }

  /**
   * {@inheritdoc}
   */
  public function load(int $id): ?array {
    $row = $this->database->select('content_graph_staging_dispatch', 'd')
      ->fields('d')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function recent(int $limit = 50): array {
    $limit = max(1, min(500, $limit));
    $rows = $this->database->select('content_graph_staging_dispatch', 'd')
      ->fields('d')
      ->orderBy('id', 'DESC')
      ->range(0, $limit)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return is_array($rows) ? $rows : [];
  }

  /**
   * {@inheritdoc}
   */
  public function purgeOlderThan(int $cutoff): int {
    return (int) $this->database->delete('content_graph_staging_dispatch')
      ->condition('dispatched_at', $cutoff, '<')
      ->execute();
  }

}
