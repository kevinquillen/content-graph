<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Default DispatchLog backed by `content_graph_staging_dispatch`.
 */
final readonly class DispatchLog implements DispatchLogInterface {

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
        'note' => $note !== NULL ? mb_substr($note, 0, 512) : NULL,
        'error' => $result->error,
        'trash_change_upper_bound' => $result->trashChangeUpperBound,
        'trash_change_count' => $result->trashChangeCount,
      ])
      ->execute();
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
      ->fetchAll(FetchAs::Associative);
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
