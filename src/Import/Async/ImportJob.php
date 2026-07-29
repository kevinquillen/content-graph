<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

/**
 * Immutable view of one content_graph_import_job row.
 *
 * Constructed by ImportJobStore; never instantiated by callers. The
 * store owns the table and only exposes typed value objects so that
 * controllers, workers, and Drush commands can't accidentally mutate
 * fields without going through state-transitioning methods.
 *
 * State machine:
 *
 *   queued ──► processing ──► completed
 *                          └─► failed
 *
 * Terminal states (completed, failed) are immutable. The store rejects
 * any transition out of a terminal state to protect against worker
 * races and double-applies.
 */
final readonly class ImportJob {

  /**
   * Constructs an ImportJob.
   *
   * @param string $jobUuid
   *   Stable identifier used in status URLs and message payloads.
   * @param string $statusToken
   *   Random 256-bit polling secret. Compared constant-time at status
   *   read time; the controller never echoes it back after the
   *   initial POST response.
   * @param string|null $requestId
   *   Client-supplied idempotency key. NULL when the caller didn't
   *   provide one — in that case the dedup guarantee on retries is
   *   waived and an editor re-click could enqueue twice.
   * @param string $packageUri
   *   Drupal stream URI (e.g. private://content-graph/jobs/{uuid}.zip)
   *   where the zip is parked. Worker deletes on terminal status.
   * @param int $packageSize
   *   Byte size of the uploaded zip.
   * @param string $packageSha256
   *   64-hex SHA-256 of the zip. Verified at receive time before this
   *   row is created.
   * @param ImportJobStatus $status
   *   Current state in the machine above.
   * @param int $attemptCount
   *   Number of times a worker has tried to process this job.
   * @param bool $rollbackOnFailure
   *   When TRUE (default), apply errors trigger full rollback. FALSE
   *   leaves partial state for operator triage — useful when an
   *   import is hitting a data shape problem you want to inspect.
   * @param string|null $operatorUuid
   *   Source site / operator id supplied at POST. Audit only.
   * @param int|null $receivedByUid
   *   Drupal user id that authenticated the POST. Authoritative for
   *   status-read authorization.
   * @param int $receivedAt
   *   Unix ts when the job row was created.
   * @param int|null $startedAt
   *   Unix ts when a worker first transitioned to "processing", or
   *   NULL while still queued.
   * @param int|null $completedAt
   *   Unix ts of terminal transition, or NULL while non-terminal.
   * @param int $progressCurrent
   *   Per-entity progress counter, updated cheaply by the applier's
   *   progress callback. Reset to 0 at processing start.
   * @param int $progressTotal
   *   Total entity count expected for this apply.
   * @param array<string, mixed>|null $report
   *   Decoded ImportReport once terminal. NULL while in-flight.
   * @param string|null $failureKind
   *   Short token (preflight_failed, apply_error, attempts_exhausted,
   *   stale_processing, cancelled) for failed jobs. NULL otherwise.
   * @param string|null $note
   *   Optional human-readable note attached at POST.
   */
  public function __construct(
    public string $jobUuid,
    public string $statusToken,
    public ?string $requestId,
    public string $packageUri,
    public int $packageSize,
    public string $packageSha256,
    public ImportJobStatus $status,
    public int $attemptCount,
    public bool $rollbackOnFailure,
    public ?string $operatorUuid,
    public ?int $receivedByUid,
    public int $receivedAt,
    public ?int $startedAt,
    public ?int $completedAt,
    public int $progressCurrent,
    public int $progressTotal,
    public ?array $report,
    public ?string $failureKind,
    public ?string $note,
  ) {
  }

  /**
   * TRUE when the job is in a terminal state (completed or failed).
   *
   * Terminal jobs are immutable; the store will refuse to transition
   * them again. Callers polling status can stop polling as soon as
   * this is TRUE.
   */
  public function isTerminal(): bool {
    return $this->status === ImportJobStatus::Completed
      || $this->status === ImportJobStatus::Failed;
  }

}
