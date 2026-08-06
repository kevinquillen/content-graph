<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Periodic retention + recovery for async import jobs.
 *
 * Called from hook_cron. Two responsibilities, both atomic-per-job:
 *
 * 1. **Stale-processing recovery.** Jobs that have been in
 *    `processing` longer than `processing_stale_seconds` are
 *    almost certainly the victim of a worker crash (the worker's
 *    `finally` cleanup never ran). Flip them to `failed` with
 *    failure_kind=stale_processing AND delete their parked zips
 *    so disk doesn't accumulate orphans.
 *
 * 2. **Retention purge.** Terminal jobs older than
 *    `job_retention_days` are deleted from the table; their zips
 *    were already removed by the worker, but if any survived a
 *    crash they're cleaned up here as well.
 *
 * The store returns the affected ImportJob rows so this service
 * can act on their package_uri without re-querying. Disk cleanup
 * is best-effort — if delete() throws, the error is logged but
 * doesn't abort the rest of the recovery pass.
 *
 * Order matters: stale recovery runs FIRST so jobs it flips to
 * `failed` are eligible for the retention purge in the same pass
 * once their completed_at timestamp ages out. v1 doesn't bother
 * with that loop; the next cron tick catches them.
 */
final readonly class AsyncImportRetentionService {

  /**
   * Default retention window (30 days). Configurable.
   */
  public const DEFAULT_RETENTION_SECONDS = 30 * 86400;

  /**
   * Default stale-processing threshold (1 hour). Configurable.
   *
   * 1h is conservative — most apply operations finish in seconds
   * or minutes. A job stuck longer than 1h almost certainly hit a
   * worker crash or deadlock; flipping to failed surfaces it to
   * the operator for investigation.
   */
  public const DEFAULT_STALE_SECONDS = 3600;

  public function __construct(
    private ImportJobStoreInterface $jobStore,
    private FileSystemInterface $fileSystem,
    private ConfigFactoryInterface $configFactory,
    private LoggerChannelFactoryInterface $loggerFactory,
  ) {
  }

  /**
   * Runs one full retention pass. Idempotent and safe to call often.
   *
   * @return array{stale_recovered: int, purged: int, zip_cleanup_failures: int}
   *   Per-pass counts surfaced for ops dashboards. zip_cleanup_failures
   *   nonzero usually indicates filesystem permissions changed under
   *   the worker — investigate.
   */
  public function run(): array {
    // Read without `?:`, because 0 is a meaningful value here and not an
    // absent one: it means never delete a job row. A NULL config value
    // still falls back, so an unconfigured site keeps the old default.
    $configured = $this->configFactory->get('content_graph.async')->get('job_retention_seconds');
    $retentionSeconds = $configured === NULL ? self::DEFAULT_RETENTION_SECONDS : (int) $configured;
    $staleSeconds = (int) $this->configFactory
      ->get('content_graph.async')
      ->get('processing_stale_seconds') ?: self::DEFAULT_STALE_SECONDS;

    $logger = $this->loggerFactory->get('content_graph_async');
    $stats = ['stale_recovered' => 0, 'purged' => 0, 'zip_cleanup_failures' => 0];

    // 1. Recover stale processing jobs and delete their orphan zips.
    $stale = $this->jobStore->markStaleProcessingAsFailed($staleSeconds);
    foreach ($stale as $job) {
      $stats['stale_recovered']++;
      if (!$this->deleteParkedZip($job->packageUri)) {
        $stats['zip_cleanup_failures']++;
      }
      $logger->warning(
        'Async retention: marked stuck-processing job {uuid} as failed (started @ {started_at}).',
        ['uuid' => $job->jobUuid, 'started_at' => $job->startedAt],
      );
    }

    // 2. Purge terminal rows past retention, and sweep their zips —
    // normally the worker already deleted those, but a crash path could
    // have left one behind.
    //
    // Retention 0 keeps the rows permanently, which is the point: the
    // record of what was imported, when, by whom and why it failed is an
    // audit trail, and it is cheap. The packages are not, so they are
    // still swept on the default window. A month-old zip is rarely what
    // anyone wants when reading a failure reason.
    $terminal = $retentionSeconds > 0
      ? $this->jobStore->purgeOlderThan($retentionSeconds)
      : $this->jobStore->terminalOlderThan(self::DEFAULT_RETENTION_SECONDS);

    foreach ($terminal as $job) {
      if ($retentionSeconds > 0) {
        $stats['purged']++;
      }
      // Best-effort: terminal jobs usually have no zip on disk
      // anymore. Don't count failures here as zip_cleanup_failures
      // because absence is expected; only log if a delete throws.
      try {
        $this->fileSystem->delete($job->packageUri);
      }
      catch (\Throwable) {
        // Expected for completed jobs whose worker cleaned up.
      }
    }

    if ($stats['stale_recovered'] > 0 || $stats['purged'] > 0) {
      $logger->info(
        'Async retention pass: stale_recovered={stale}, purged={purged}, zip_cleanup_failures={fail}',
        [
          'stale' => $stats['stale_recovered'],
          'purged' => $stats['purged'],
          'fail' => $stats['zip_cleanup_failures'],
        ],
      );
    }

    return $stats;
  }

  /**
   * Deletes a parked zip, returning TRUE on success.
   */
  private function deleteParkedZip(string $packageUri): bool {
    try {
      $this->fileSystem->delete($packageUri);
      return TRUE;
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('content_graph_async')->error(
        'Async retention: failed to delete parked zip at {uri}: {msg}',
        ['uri' => $packageUri, 'msg' => $e->getMessage()],
      );
      return FALSE;
    }
  }

}
