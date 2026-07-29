<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelInterface;

/**
 * Sweeps stranded packages out of the outbound directory.
 *
 * The dispatcher unlinks its temp file in a finally so the common
 * path leaves nothing behind. The escape hatches this covers:
 *
 * - Process crash between build and unlink (segfault, OOM, web
 *   server kill mid-request).
 * - Unlink failed for any reason (permissions race, NFS hiccup).
 *
 * Files older than DEFAULT_STALE_SECONDS — 10 minutes — are
 * deleted. A staging push that took longer than that is already
 * past its HTTP timeout, so the package is dead regardless.
 *
 * Called from content_graph_staging_cron(). Pure best-effort: any
 * delete error is logged and we move on.
 */
final readonly class StagingRetentionService {

  /**
   * Threshold for "stranded": files older than this get deleted.
   *
   * 10 minutes covers the default 600s push timeout with margin.
   * Operator can raise the destination's timeout above this without
   * issue — the file is in active use during a push, mtime advances,
   * and a successful push deletes the file in dispatcher's finally.
   */
  public const DEFAULT_STALE_SECONDS = 600;

  public function __construct(
    private FileSystemInterface $fileSystem,
    private TimeInterface $time,
    private DispatchLogInterface $dispatchLog,
    private ConfigFactoryInterface $configFactory,
    private LoggerChannelInterface $logger,
  ) {
  }

  /**
   * Sweeps the outbound dir, returns counts.
   *
   * @return array{scanned: int, deleted: int, failed: int}
   *   Counts of files scanned, deleted, and failed to delete.
   */
  public function run(int $staleSeconds = self::DEFAULT_STALE_SECONDS): array {
    $dirUri = StagingDispatcher::OUTBOUND_DIR_URI;
    $realDir = $this->fileSystem->realpath($dirUri);
    if (!is_string($realDir) || !is_dir($realDir)) {
      return ['scanned' => 0, 'deleted' => 0, 'failed' => 0];
    }
    $threshold = $this->time->getCurrentTime() - max(60, $staleSeconds);
    $stats = ['scanned' => 0, 'deleted' => 0, 'failed' => 0];

    $iterator = new \DirectoryIterator($realDir);
    foreach ($iterator as $entry) {
      if ($entry->isDot() || !$entry->isFile()) {
        continue;
      }
      $stats['scanned']++;
      $mtime = $entry->getMTime();
      if ($mtime > $threshold) {
        continue;
      }
      $path = $entry->getPathname();
      if (@unlink($path)) {
        $stats['deleted']++;
        $this->logger->info('Stranded staging package deleted: %path (age=%age s)', [
          '%path' => $path,
          '%age' => $this->time->getCurrentTime() - $mtime,
        ]);
      }
      else {
        $stats['failed']++;
        $this->logger->warning('Failed to delete stranded staging package %path', ['%path' => $path]);
      }
    }
    return $stats;
  }

  /**
   * Purges dispatch log rows older than configured retention.
   *
   * Called from hook_cron after the temp-file sweep. Retention 0
   * keeps everything (operator opt-out).
   *
   * @return int
   *   Number of rows purged.
   */
  public function purgeDispatchLog(): int {
    $retention = (int) $this->configFactory
      ->get('content_graph_staging.settings')
      ->get('dispatch_log_retention_seconds');
    if ($retention <= 0) {
      return 0;
    }
    $cutoff = $this->time->getCurrentTime() - $retention;
    $deleted = $this->dispatchLog->purgeOlderThan($cutoff);
    if ($deleted > 0) {
      $this->logger->info('Purged %count dispatch log row(s) older than %cutoff', [
        '%count' => $deleted,
        '%cutoff' => date('c', $cutoff),
      ]);
    }
    return $deleted;
  }

}
