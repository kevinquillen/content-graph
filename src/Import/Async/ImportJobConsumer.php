<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Default implementation of the import job consumer.
 *
 * Wraps ImportApplier::apply() with the job-lifecycle plumbing:
 *
 * - Claim via ImportJobStore::markProcessing (SELECT FOR UPDATE)
 * - Run apply() with a progress callback that updates the job row
 *   cheaply at each batch boundary so polling status sees movement
 * - Translate the applier's report and exceptions into a terminal
 *   transition on the job row
 * - Delete the parked zip from private:// in a finally block so the
 *   filesystem doesn't accumulate orphans even when apply throws
 *
 * Idempotent against redelivery: a second consume() of the same
 * message either claims an already-completed job (load returns
 * terminal status → return immediately) or loses the markProcessing
 * race (returns NULL → return immediately). Apply runs at most once.
 *
 * Configuration:
 * - `content_graph.async.max_attempts` (int, default 3): when a
 *   message redelivers more times than this, the consumer marks the
 *   job failed with AttemptsExhausted instead of retrying.
 */
final readonly class ImportJobConsumer implements ImportJobConsumerInterface {

  /**
   * Default cap on apply retries before giving up.
   *
   * Conservative — most apply failures are deterministic (preflight
   * gaps, schema mismatch) and re-running 3 times wastes worker
   * cycles. Operators with transient infrastructure issues can raise
   * via config.
   */
  private const DEFAULT_MAX_ATTEMPTS = 3;

  public function __construct(
    private ImportJobStoreInterface $jobStore,
    private ImportApplierInterface $applier,
    private FileSystemInterface $fileSystem,
    private LoggerChannelFactoryInterface $loggerFactory,
    private int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function consume(ImportPackageReceivedMessage $message): void {
    $logger = $this->loggerFactory->get('content_graph_async');
    $job = $this->jobStore->load($message->jobUuid);
    if ($job === NULL) {
      // Row was purged between enqueue and consume (retention cron
      // racing the worker — vanishingly rare but possible). Nothing
      // to do; the parked zip is gone too.
      $logger->warning('Async consume: job {uuid} not found; assuming purged.', ['uuid' => $message->jobUuid]);
      return;
    }
    if ($job->status->isTerminal()) {
      // Already terminal — another worker handled it, or the cron's
      // stale-processing recovery fired. Don't double-apply.
      return;
    }

    $claimed = $this->jobStore->markProcessing($message->jobUuid);
    if ($claimed === NULL) {
      // Either already-claimed-by-another-worker (lost the FOR UPDATE
      // race), or the row transitioned to terminal between the load
      // above and the markProcessing call. Either way, this consumer
      // is not the owner.
      return;
    }

    // Attempt-count cap: if this worker is the Nth retry, give up
    // rather than re-running indefinitely. The plus-one is because
    // markProcessing has already bumped the counter — value of 1
    // means "first try", maxAttempts=3 means we abort once it hits 4.
    if ($claimed->attemptCount > $this->maxAttempts) {
      $this->jobStore->markFailed(
        $message->jobUuid,
        ImportJobFailureKind::AttemptsExhausted,
        NULL,
        sprintf('Exceeded max_attempts=%d after %d attempts.', $this->maxAttempts, $claimed->attemptCount),
      );
      $this->cleanupParkedZip($claimed->packageUri);
      $logger->error(
        'Async consume: job {uuid} parked failed after {n} attempts.',
        ['uuid' => $message->jobUuid, 'n' => $claimed->attemptCount],
      );
      return;
    }

    $logger->info(
      'Async consume: claimed job {uuid} (attempt {n}, package {size} bytes).',
      [
        'uuid' => $message->jobUuid,
        'n' => $claimed->attemptCount,
        'size' => $claimed->packageSize,
      ],
    );

    $packagePath = $this->fileSystem->realpath($claimed->packageUri);
    if ($packagePath === FALSE || !file_exists($packagePath)) {
      // Parked zip is missing — disk-level recovery scenarios (rsync
      // ran, FS got cleaned) or a misconfiguration. We can't apply
      // without bytes; mark failed and let the operator triage.
      $this->jobStore->markFailed(
        $message->jobUuid,
        ImportJobFailureKind::ApplyError,
        NULL,
        sprintf('Parked package missing on disk at %s; cannot apply.', $claimed->packageUri),
      );
      return;
    }

    $progressCallback = function (int $processed, int $total) use ($message): void {
      $this->jobStore->updateProgress($message->jobUuid, $processed, $total);
    };

    try {
      $report = $this->applier->apply(
        packagePath: $packagePath,
        operatorUuid: $claimed->operatorUuid,
        progress: $progressCallback,
        rollbackOnFailure: $claimed->rollbackOnFailure,
      );
      $reportArray = method_exists($report, 'toArray') ? $report->toArray() : (array) $report;

      // A report that says it did not complete is a failure, and has to be
      // recorded as one. The applier returns rather than throws when it
      // refuses — a plan carrying a blocking status, a preflight finding —
      // so the only signal is the report itself, and marking every returned
      // report complete made a refusal indistinguishable from a success.
      //
      // The consequence was not cosmetic: an operator watching a package
      // get blocked saw "completed", nothing changed on the site, and
      // nothing anywhere said why. Every listing and every status poll
      // inherited it.
      if (!$report->completed) {
        // Never started means the plan or the preflight refused before any
        // write; started-but-unfinished means the apply aborted partway,
        // which is a different problem with a different remedy.
        $kind = $report->started
          ? ImportJobFailureKind::ApplyError
          : ImportJobFailureKind::PreflightFailed;
        $this->jobStore->markFailed(
          $message->jobUuid,
          $kind,
          $reportArray,
          $report->abortReason ?? 'Import did not complete; no reason recorded.',
        );
        $logger->warning(
          'Async consume: job {uuid} did not apply ({kind}): {reason}',
          [
            'uuid' => $message->jobUuid,
            'kind' => $kind->value,
            'reason' => $report->abortReason ?? '(no reason recorded)',
          ],
        );
        return;
      }

      $this->jobStore->markComplete($message->jobUuid, $reportArray);
      $logger->info(
        'Async consume: job {uuid} completed.',
        ['uuid' => $message->jobUuid],
      );
    }
    catch (\Throwable $e) {
      $this->jobStore->markFailed(
        $message->jobUuid,
        ImportJobFailureKind::ApplyError,
        NULL,
        $this->safeExceptionSummary($e),
      );
      $logger->error(
        'Async consume: job {uuid} failed: {message}',
        ['uuid' => $message->jobUuid, 'message' => $e->getMessage()],
      );
    }
    finally {
      // Delete the parked zip on terminal transition. Worker crash
      // BEFORE this point leaves the zip behind; the stale-processing
      // cron recovery handles that case by returning the affected job
      // rows for cron to GC.
      $this->cleanupParkedZip($claimed->packageUri);
    }
  }

  /**
   * Removes the parked zip from private://, ignoring errors.
   *
   * Best-effort cleanup; the stale-processing cron is the safety net
   * if this fails. We don't want a delete-side issue to mask the
   * applier's outcome.
   */
  private function cleanupParkedZip(string $packageUri): void {
    try {
      $this->fileSystem->delete($packageUri);
    }
    catch (\Throwable) {
      // Cron recovery handles persistent failures.
    }
  }

  /**
   * Produces a one-line, PII-light error summary for the report.
   *
   * Full stack lives in the logger. The report's `error` field is
   * shown to operators in admin/Drush surfaces, so it stays terse.
   */
  private function safeExceptionSummary(\Throwable $e): string {
    return sprintf('%s: %s', $e::class, $e->getMessage());
  }

}
