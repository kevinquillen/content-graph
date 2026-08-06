<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

/**
 * Defines the gateway for the content_graph_import_job table.
 *
 * Sole owner of writes to the table. The HTTP controller, the queue
 * worker, the cron retention task, and the admin/Drush surfaces all
 * route through this interface rather than building their own queries.
 * That single chokepoint is what lets us enforce the state machine,
 * the dedup guarantee, and the FOR UPDATE locking from one place.
 */
interface ImportJobStoreInterface {

  /**
   * Creates a new job, or returns the existing one for the same request_id.
   *
   * Idempotency contract: when `$requestId` is non-NULL and a row with
   * the same request_id already exists, this method returns that
   * existing row UNCHANGED. No new row is written; no new status_token
   * is minted. This is the POST-side dedup that protects against
   * double-clicked "Send to Staging" submissions and against retries
   * after a flaky network where the client didn't receive the original
   * response.
   *
   * When `$requestId` is NULL, every call creates a fresh row — the
   * caller is opting out of the dedup guarantee.
   *
   * The caller supplies `$jobUuid` so the package's filesystem path
   * (private://content-graph/jobs/{job_uuid}.zip) can be built BEFORE
   * the row exists. On a dedup hit, the returned ImportJob's jobUuid
   * differs from the supplied one — caller uses that signal to clean
   * up its just-written file.
   *
   * @param string $jobUuid
   *   Caller-generated UUID for this attempt. The store records it
   *   when no dedup hit occurs; on dedup, the returned job carries
   *   the original (winner's) jobUuid instead.
   * @param string $packageUri
   *   Drupal stream URI of the parked zip. Already written by the
   *   controller before this call.
   * @param int $packageSize
   *   Byte size of the parked zip.
   * @param string $packageSha256
   *   64-hex SHA-256 of the parked zip, already verified.
   * @param string|null $requestId
   *   Optional client-supplied idempotency key.
   * @param bool $rollbackOnFailure
   *   Per-job override; defaults TRUE at the controller.
   * @param string|null $operatorUuid
   *   Source site / operator id for audit. Not authoritative for
   *   authorization.
   * @param int|null $receivedByUid
   *   Drupal user id authenticated at POST. Authoritative for
   *   subsequent status-read auth checks.
   * @param string|null $note
   *   Optional human note carried along to the dashboard.
   *
   * @return ImportJob
   *   The persisted job — either freshly inserted or the existing
   *   request_id-matched row. Caller distinguishes via received_at if
   *   it cares.
   */
  public function createOrReturnExisting(
    string $jobUuid,
    string $packageUri,
    int $packageSize,
    string $packageSha256,
    ?string $requestId,
    bool $rollbackOnFailure,
    ?string $operatorUuid,
    ?int $receivedByUid,
    ?string $note,
  ): ImportJob;

  /**
   * Loads a job by uuid, or NULL when not found.
   *
   * Does NOT validate the status_token — callers needing authorization
   * (the status controller, the cancel controller) must compare the
   * loaded job's $statusToken against the inbound header using a
   * constant-time comparison.
   */
  public function load(string $jobUuid): ?ImportJob;

  /**
   * Atomically transitions a job from queued to processing.
   *
   * Implementation uses SELECT ... FOR UPDATE inside a transaction so
   * a second worker that races to claim the same job blocks until the
   * first worker either commits the transition or rolls back. The
   * second worker then observes status=processing and short-circuits.
   *
   * This is the v1 substitute for true distributed locking. Drupal
   * Queue API leases protect us from most races, but a misconfigured
   * lease or a partitioned network can still deliver the same message
   * twice — this method makes that safe.
   *
   * Returns the locked-and-mutated job on success, or NULL when the
   * job is not in `queued` (already picked up, terminal, or unknown).
   * Side effects: increments attempt_count, stamps started_at, resets
   * progress counters.
   *
   * @return ImportJob|null
   *   The job in `processing` state, or NULL if not transitioned.
   */
  public function markProcessing(string $jobUuid): ?ImportJob;

  /**
   * Updates per-entity progress counters.
   *
   * Cheap unlocked UPDATE; the applier's progress callback calls this
   * at every batch boundary. Status readers see the latest counters
   * on their next poll. NOT a state transition — does nothing if the
   * job isn't currently in `processing`.
   */
  public function updateProgress(string $jobUuid, int $current, int $total): void;

  /**
   * Transitions a processing job to `completed` with its final report.
   *
   * Rejects (throws) if the job isn't in `processing`; the only legal
   * predecessor for `completed` is `processing`. Stamps completed_at.
   * Persists the full report JSON.
   */
  public function markComplete(string $jobUuid, array $report): void;

  /**
   * Transitions a job to `failed` with a kind, report, and error summary.
   *
   * Legal predecessors: `processing` (apply failed mid-flight) OR
   * `queued` (controller-side preflight rejection that wrote the row
   * before realizing the package was bad — rare but possible). Refuses
   * to overwrite a terminal status.
   *
   * @param string $jobUuid
   *   Identifier of the job to fail.
   * @param \Drupal\content_graph\Import\Async\ImportJobFailureKind $kind
   *   The failure category to record.
   * @param array<string, mixed>|null $report
   *   Partial report if the applier produced one before failing; NULL
   *   for failures that occurred before any apply ran.
   * @param string|null $errorSummary
   *   Single-line summary suitable for display. Stack traces and PII
   *   stay in logs; this string is shown to operators.
   */
  public function markFailed(
    string $jobUuid,
    ImportJobFailureKind $kind,
    ?array $report,
    ?string $errorSummary,
  ): void;

  /**
   * Marks a queued job as cancelled.
   *
   * Returns TRUE when the job was queued (and is now failed/cancelled),
   * FALSE when the job is already processing or terminal. Mid-job
   * cancellation is v2+ work.
   */
  public function cancelQueued(string $jobUuid): bool;

  /**
   * Lists jobs for one operator UUID, newest first.
   *
   * @param string $operatorUuid
   *   The operator's UUID to filter by.
   * @param int $limit
   *   Page size.
   * @param int $offset
   *   Page offset.
   *
   * @return list<ImportJob>
   *   The operator's jobs, newest first.
   */
  public function listForOperator(string $operatorUuid, int $limit = 50, int $offset = 0): array;

  /**
   * Lists recent jobs across all operators, newest first.
   *
   * Admin/Drush surfaces use this for "what's happening right now"
   * views. Returns at most $limit rows; large sites should paginate
   * via $offset.
   *
   * @return list<ImportJob>
   *   Recent jobs across all operators, newest first.
   */
  public function listAll(int $limit = 50, int $offset = 0): array;

  /**
   * Deletes rows for terminal jobs older than $retentionSeconds.
   *
   * Returns the rows that were deleted so the caller can verify
   * package_uri cleanliness on disk. Under normal operation the
   * worker already deleted the zip at terminal transition, but a
   * worker that crashed before its `finally` ran can leave an
   * orphaned zip behind even after the DB row times out — the
   * cron task uses the returned list to GC those.
   *
   * @return list<ImportJob>
   *   Jobs that were purged. Empty when nothing was eligible.
   */
  public function purgeOlderThan(int $retentionSeconds): array;

  /**
   * Lists terminal jobs older than a window, without deleting anything.
   *
   * The read-only half of ::purgeOlderThan(), for sites that keep their
   * job history permanently but still want the packages swept off disk.
   * The audit trail is cheap to keep; the zips are not.
   *
   * @param int $olderThanSeconds
   *   How long a job must have been terminal to be listed.
   *
   * @return list<ImportJob>
   *   Matching jobs. Empty when nothing is eligible.
   */
  public function terminalOlderThan(int $olderThanSeconds): array;

  /**
   * Marks "processing" jobs as failed when stuck longer than the cap.
   *
   * Worker crashes leave rows orphaned in `processing` forever; this
   * recovery is run by hook_cron and surfaces those rows for
   * operators. Sets status=failed + failure_kind=stale_processing
   * + completed_at=now.
   *
   * Returns the now-failed jobs so the caller can delete each one's
   * package_uri from disk. The worker that owned them crashed before
   * its `finally` cleanup ran, so the zips are still on the
   * filesystem holding disk space.
   *
   * @return list<ImportJob>
   *   Jobs that were flipped from processing → failed. Empty when
   *   no jobs were stale.
   */
  public function markStaleProcessingAsFailed(int $staleSeconds): array;

}
