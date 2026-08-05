<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Trash;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Logger\LoggerChannelInterface;

/**
 * Polls dispatched Trash changes and advances cursors on remote completion.
 */
final readonly class TrashDispatchAcknowledger {

  public function __construct(
    private Connection $database,
    private AsyncRemoteImportClientInterface $remoteClient,
    private TrashChangeTracker $tracker,
    private LoggerChannelInterface $logger,
  ) {
  }

  /**
   * Polls a bounded number of outstanding Trash-bearing dispatches.
   */
  public function run(int $limit = 25): void {
    $rows = $this->database->select('content_graph_staging_dispatch', 'd')
      ->fields('d')
      ->condition('status', 'sent')
      ->condition('trash_change_upper_bound', 0, '>')
      ->orderBy('id', 'ASC')
      ->range(0, max(1, min(100, $limit)))
      ->execute()
      ->fetchAll(FetchAs::Associative);
    foreach ($rows as $row) {
      $destination = StagingDestination::load((string) $row['destination_id']);
      if ($destination === NULL || empty($row['remote_job_uuid']) || empty($row['status_token'])) {
        continue;
      }
      try {
        $payload = $this->remoteClient->getStatus(
          $destination->getBaseUrl(),
          (string) $row['remote_job_uuid'],
          (string) $row['status_token'],
        );
        $this->observe($row, $payload);
      }
      catch (\Throwable $e) {
        $this->logger->notice('Could not poll Trash-bearing dispatch @id: @message', [
          '@id' => (int) $row['id'],
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Applies one remote status payload to a dispatch and its cursor.
   *
   * @param array<string, mixed> $row
   *   Local dispatch log row.
   * @param array<string, mixed> $payload
   *   Remote job status payload.
   */
  public function observe(array $row, array $payload): void {
    $status = (string) ($payload['status'] ?? '');
    if ($status === 'completed') {
      $this->tracker->acknowledge(
        (string) $row['destination_id'],
        (int) ($row['trash_change_upper_bound'] ?? 0),
      );
      $this->database->update('content_graph_staging_dispatch')
        ->fields(['status' => 'completed'])
        ->condition('id', (int) $row['id'])
        ->execute();
    }
    elseif ($status === 'failed') {
      $this->database->update('content_graph_staging_dispatch')
        ->fields([
          'status' => 'failed',
          'error' => 'Remote import failed; pending Trash changes remain unacknowledged.',
        ])
        ->condition('id', (int) $row['id'])
        ->execute();
    }
  }

}
