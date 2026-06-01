<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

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
    int $rootCount,
    ?string $note,
  ): int {
    return (int) $this->database->insert('content_graph_staging_dispatch')
      ->fields([
        'dispatched_at' => $this->time->getCurrentTime(),
        'dispatched_by_uid' => $userId,
        'destination_id' => $result->destinationId,
        'package_uuid' => $result->packageUuid,
        'remote_job_uuid' => $result->remoteJobUuid ?? '',
        'status' => $result->isSuccess() ? 'sent' : 'failed',
        'bytes_uploaded' => $result->bytesUploaded,
        'root_count' => $rootCount,
        'note' => $note !== NULL ? mb_substr($note, 0, 512) : NULL,
        'error' => $result->error,
      ])
      ->execute();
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

}
