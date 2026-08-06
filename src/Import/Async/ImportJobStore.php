<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Owns the content_graph_import_job table.
 *
 * Every controller, worker, and Drush command that touches the table
 * goes through this class. The benefit is a single chokepoint for:
 *
 * - **State machine enforcement.** Terminal jobs can't be re-mutated;
 *   you can't skip queued → completed; failed and completed cannot
 *   transition further.
 * - **Idempotent create via request_id.** Two concurrent POSTs with
 *   the same request_id observe identical responses; the loser of the
 *   insert race returns the winner's row rather than creating a
 *   duplicate.
 * - **Atomic claim via SELECT FOR UPDATE.** Two queue workers that
 *   race for the same job both reach markProcessing(); the row lock
 *   serializes them, only one observes status=queued and transitions
 *   it, the other returns NULL.
 *
 * The implementation deliberately avoids the merge() helper. Merge
 * shapes don't surface unique-constraint violations cleanly — we want
 * to catch the constraint failure and resolve to the existing row
 * rather than silently update fields.
 *
 * Database engine support:
 *
 * - **MySQL / MariaDB (InnoDB) — primary target.** SELECT FOR UPDATE
 *   takes a row-level lock; concurrent workers serialize on that lock
 *   inside their respective transactions. lock_wait_timeout (default
 *   50s) bounds how long markProcessing() can wait before throwing.
 *   Deadlock is structurally impossible here because each call locks
 *   exactly one row (job_uuid is the PK), so there is no varying
 *   acquisition order to deadlock against itself.
 * - **PostgreSQL.** Same semantics with row-level locks; isolation
 *   level affects when re-reads see committed changes. The default
 *   READ COMMITTED is correct for this code.
 * - **SQLite (test runs).** No row-level locks; the engine serializes
 *   the whole database. Functionally correct (the state-check after
 *   the FOR UPDATE still gates the transition) but doesn't exercise
 *   the contention path that prod MySQL would. Treat SQLite kernel
 *   tests as logic-correctness only, not concurrency proof.
 */
final readonly class ImportJobStore implements ImportJobStoreInterface {

  private const TABLE = 'content_graph_import_job';

  public function __construct(
    private GraphDatabaseInterface $database,
    private TimeInterface $time,
  ) {
  }

  /**
   * {@inheritdoc}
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
  ): ImportJob {
    // Fast path: requestId given AND a row with it already exists.
    // Common case for a double-clicked editor button — the second
    // POST arrives after the first has already written its row but
    // before its 202 has been received.
    if ($requestId !== NULL) {
      $existing = $this->loadByRequestId($requestId);
      if ($existing !== NULL) {
        return $existing;
      }
    }

    $row = [
      'job_uuid' => $jobUuid,
      'status_token' => $this->generateStatusToken(),
      'request_id' => $requestId,
      'package_uri' => $packageUri,
      'package_size' => $packageSize,
      'package_sha256' => $packageSha256,
      'status' => ImportJobStatus::Queued->value,
      'attempt_count' => 0,
      'rollback_on_failure' => $rollbackOnFailure ? 1 : 0,
      'operator_uuid' => $operatorUuid,
      'received_by_uid' => $receivedByUid,
      'received_at' => $this->time->getCurrentTime(),
      'started_at' => NULL,
      'completed_at' => NULL,
      'progress_current' => 0,
      'progress_total' => 0,
      'report' => NULL,
      'failure_kind' => NULL,
      'note' => $note,
    ];

    try {
      $this->database->connection()->insert(self::TABLE)
        ->fields($row)
        ->execute();
    }
    catch (IntegrityConstraintViolationException $e) {
      // Race: another POST with the same request_id inserted while
      // we were preparing ours. Re-read and return that row — the
      // dedup guarantee still holds because the OTHER caller will
      // get a 202 with the same job_uuid that we're about to return.
      if ($requestId !== NULL) {
        $existing = $this->loadByRequestId($requestId);
        if ($existing !== NULL) {
          return $existing;
        }
      }
      // Re-throw: this isn't a request_id collision, so we have no
      // way to recover — could be a duplicate job_uuid (vanishingly
      // unlikely given UUID-v4 entropy) or a schema issue.
      throw $e;
    }

    $loaded = $this->load($row['job_uuid']);
    if ($loaded === NULL) {
      // Unreachable under normal operation — the row was just
      // inserted on the same connection. If this hits, the schema
      // or DB is misconfigured.
      throw new \RuntimeException('Inserted import job could not be read back: ' . $row['job_uuid']);
    }
    return $loaded;
  }

  /**
   * {@inheritdoc}
   */
  public function load(string $jobUuid): ?ImportJob {
    $row = $this->database->connection()
      ->select(self::TABLE, 'j')
      ->fields('j')
      ->condition('job_uuid', $jobUuid)
      ->execute()
      ->fetchAssoc();
    return $row === FALSE || $row === NULL ? NULL : $this->hydrate($row);
  }

  /**
   * {@inheritdoc}
   */
  public function markProcessing(string $jobUuid): ?ImportJob {
    $connection = $this->database->connection();
    // SELECT FOR UPDATE only acquires a row lock when the SELECT runs
    // inside a transaction. The transaction also frames the
    // subsequent UPDATE so the lock and the write commit atomically;
    // any second worker waiting on the same row blocks here, then
    // observes the post-write status when its SELECT releases.
    //
    // Deadlock is structurally impossible: this method locks exactly
    // one row (job_uuid is the primary key, looked up by equality).
    // Deadlocks require >=2 transactions acquiring >=2 locks in
    // opposite orders — neither applies here.
    $txn = $connection->startTransaction();
    try {
      $row = $connection->select(self::TABLE, 'j')
        ->fields('j')
        ->condition('job_uuid', $jobUuid)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if ($row === FALSE || $row === NULL) {
        return NULL;
      }
      if ($row['status'] !== ImportJobStatus::Queued->value) {
        // Already claimed (or terminal). Release lock; no transition.
        return NULL;
      }
      $now = $this->time->getCurrentTime();
      $newAttempt = (int) $row['attempt_count'] + 1;
      $connection->update(self::TABLE)
        ->fields([
          'status' => ImportJobStatus::Processing->value,
          'attempt_count' => $newAttempt,
          'started_at' => $now,
          'progress_current' => 0,
          'progress_total' => 0,
        ])
        ->condition('job_uuid', $jobUuid)
        ->execute();
      $row['status'] = ImportJobStatus::Processing->value;
      $row['attempt_count'] = $newAttempt;
      $row['started_at'] = $now;
      $row['progress_current'] = 0;
      $row['progress_total'] = 0;
      return $this->hydrate($row);
    }
    catch (\Throwable $e) {
      $txn->rollBack();
      throw $e;
    }
    // Transaction commits on $txn destruction at end of method scope.
  }

  /**
   * {@inheritdoc}
   */
  public function updateProgress(string $jobUuid, int $current, int $total): void {
    $this->database->connection()->update(self::TABLE)
      ->fields(['progress_current' => $current, 'progress_total' => $total])
      ->condition('job_uuid', $jobUuid)
      ->condition('status', ImportJobStatus::Processing->value)
      ->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function markComplete(string $jobUuid, array $report): void {
    $this->transitionTerminal(
      $jobUuid,
      ImportJobStatus::Completed,
      $report,
      NULL,
      NULL,
      [ImportJobStatus::Processing],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function markFailed(
    string $jobUuid,
    ImportJobFailureKind $kind,
    ?array $report,
    ?string $errorSummary,
  ): void {
    // Failures may originate at preflight (job still queued) or
    // mid-apply (job processing). Both are legal predecessors;
    // terminal states are not.
    $this->transitionTerminal(
      $jobUuid,
      ImportJobStatus::Failed,
      $report,
      $kind,
      $errorSummary,
      [ImportJobStatus::Queued, ImportJobStatus::Processing],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function cancelQueued(string $jobUuid): bool {
    $affected = $this->database->connection()->update(self::TABLE)
      ->fields([
        'status' => ImportJobStatus::Failed->value,
        'failure_kind' => ImportJobFailureKind::Cancelled->value,
        'completed_at' => $this->time->getCurrentTime(),
      ])
      ->condition('job_uuid', $jobUuid)
      ->condition('status', ImportJobStatus::Queued->value)
      ->execute();
    return $affected > 0;
  }

  /**
   * {@inheritdoc}
   */
  public function listForOperator(string $operatorUuid, int $limit = 50, int $offset = 0): array {
    // job_uuid is a deterministic tiebreaker for rows that share
    // received_at — bursts of POSTs from the same operator in the
    // same second would otherwise have undefined ordering.
    $rows = $this->database->connection()
      ->select(self::TABLE, 'j')
      ->fields('j')
      ->condition('operator_uuid', $operatorUuid)
      ->orderBy('received_at', 'DESC')
      ->orderBy('job_uuid', 'DESC')
      ->range($offset, $limit)
      ->execute()
      ->fetchAll(FetchAs::Associative);
    return array_map(fn (array $row): ImportJob => $this->hydrate($row), $rows);
  }

  /**
   * {@inheritdoc}
   */
  public function listAll(int $limit = 50, int $offset = 0): array {
    $rows = $this->database->connection()
      ->select(self::TABLE, 'j')
      ->fields('j')
      ->orderBy('received_at', 'DESC')
      ->orderBy('job_uuid', 'DESC')
      ->range($offset, $limit)
      ->execute()
      ->fetchAll(FetchAs::Associative);
    return array_map(fn (array $row): ImportJob => $this->hydrate($row), $rows);
  }

  /**
   * {@inheritdoc}
   */
  public function purgeOlderThan(int $retentionSeconds): array {
    $cutoff = $this->time->getCurrentTime() - $retentionSeconds;
    $connection = $this->database->connection();
    // SELECT before DELETE so we can return the affected rows.
    // The two statements run inside a transaction so a concurrent
    // worker can't sneak a status change between them.
    $txn = $connection->startTransaction();
    try {
      $rows = $connection->select(self::TABLE, 'j')
        ->fields('j')
        ->condition('status', [
          ImportJobStatus::Completed->value,
          ImportJobStatus::Failed->value,
        ], 'IN')
        ->condition('completed_at', $cutoff, '<')
        ->execute()
        ->fetchAll(FetchAs::Associative);
      if ($rows === []) {
        return [];
      }
      $jobUuids = array_map(static fn (array $r): string => (string) $r['job_uuid'], $rows);
      $connection->delete(self::TABLE)
        ->condition('job_uuid', $jobUuids, 'IN')
        ->execute();
      return array_map(fn (array $row): ImportJob => $this->hydrate($row), $rows);
    }
    catch (\Throwable $e) {
      $txn->rollBack();
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function terminalOlderThan(int $olderThanSeconds): array {
    $cutoff = $this->time->getCurrentTime() - $olderThanSeconds;
    $rows = $this->database->connection()->select(self::TABLE, 'j')
      ->fields('j')
      ->condition('status', [
        ImportJobStatus::Completed->value,
        ImportJobStatus::Failed->value,
      ], 'IN')
      ->condition('completed_at', $cutoff, '<')
      ->execute()
      ->fetchAll(FetchAs::Associative);

    return array_map(fn (array $row): ImportJob => $this->hydrate($row), $rows);
  }

  /**
   * {@inheritdoc}
   */
  public function markStaleProcessingAsFailed(int $staleSeconds): array {
    $cutoff = $this->time->getCurrentTime() - $staleSeconds;
    $now = $this->time->getCurrentTime();
    $connection = $this->database->connection();
    // Same SELECT-then-UPDATE-inside-transaction pattern as purge:
    // we need the affected rows to return AND atomicity against a
    // concurrent worker that might transition one of them on its own.
    $txn = $connection->startTransaction();
    try {
      $rows = $connection->select(self::TABLE, 'j')
        ->fields('j')
        ->condition('status', ImportJobStatus::Processing->value)
        ->condition('started_at', $cutoff, '<')
        ->execute()
        ->fetchAll(FetchAs::Associative);
      if ($rows === []) {
        return [];
      }
      $jobUuids = array_map(static fn (array $r): string => (string) $r['job_uuid'], $rows);
      $connection->update(self::TABLE)
        ->fields([
          'status' => ImportJobStatus::Failed->value,
          'failure_kind' => ImportJobFailureKind::StaleProcessing->value,
          'completed_at' => $now,
        ])
        ->condition('job_uuid', $jobUuids, 'IN')
        ->condition('status', ImportJobStatus::Processing->value)
        ->execute();
      // Re-hydrate with the new status/failure_kind/completed_at so
      // the returned ImportJob reflects post-update state. Mutating
      // the raw rows is cheaper than a second SELECT.
      return array_map(function (array $row) use ($now): ImportJob {
        $row['status'] = ImportJobStatus::Failed->value;
        $row['failure_kind'] = ImportJobFailureKind::StaleProcessing->value;
        $row['completed_at'] = $now;
        return $this->hydrate($row);
      }, $rows);
    }
    catch (\Throwable $e) {
      $txn->rollBack();
      throw $e;
    }
  }

  /**
   * Shared body for markComplete / markFailed terminal transitions.
   *
   * Guards against terminal-state mutation by gating the UPDATE on a
   * whitelist of legal predecessor statuses. The condition is a
   * single-statement filter, so the gate is atomic — no race window
   * between read and write.
   *
   * @param string $jobUuid
   *   Identifier of the job being transitioned.
   * @param \Drupal\content_graph\Import\Async\ImportJobStatus $to
   *   The terminal status to move the job into.
   * @param array<string, mixed>|null $report
   *   The report payload to persist, or NULL when none exists.
   * @param \Drupal\content_graph\Import\Async\ImportJobFailureKind|null $failureKind
   *   The failure category for failed transitions, or NULL otherwise.
   * @param string|null $errorSummary
   *   Single-line error summary, or NULL on success.
   * @param list<ImportJobStatus> $legalFrom
   *   States the job is allowed to be in immediately before this
   *   transition.
   */
  private function transitionTerminal(
    string $jobUuid,
    ImportJobStatus $to,
    ?array $report,
    ?ImportJobFailureKind $failureKind,
    ?string $errorSummary,
    array $legalFrom,
  ): void {
    $reportPayload = $report;
    if ($reportPayload === NULL && $errorSummary !== NULL) {
      // Capture the error summary inside the report when no caller-
      // supplied report exists, so admin/Drush surfaces have one
      // canonical place to read.
      $reportPayload = ['error' => $errorSummary];
    }
    elseif ($reportPayload !== NULL && $errorSummary !== NULL) {
      $reportPayload['error'] = $errorSummary;
    }

    $reportJson = NULL;
    if ($reportPayload !== NULL) {
      // JSON_THROW_ON_ERROR surfaces non-UTF8 bytes / circular refs /
      // resource handles as exceptions instead of silently writing
      // FALSE (which the column would coerce to '' and lose all
      // diagnostic value). Callers handle the JsonException by
      // sanitizing the report before retry, or by passing a NULL
      // report with an errorSummary set.
      $reportJson = json_encode($reportPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    $affected = $this->database->connection()->update(self::TABLE)
      ->fields([
        'status' => $to->value,
        'failure_kind' => $failureKind?->value,
        'completed_at' => $this->time->getCurrentTime(),
        'report' => $reportJson,
      ])
      ->condition('job_uuid', $jobUuid)
      ->condition('status', array_map(static fn (ImportJobStatus $s): string => $s->value, $legalFrom), 'IN')
      ->execute();

    if ($affected === 0) {
      // Either unknown uuid or terminal-state mutation attempt.
      $current = $this->load($jobUuid);
      if ($current === NULL) {
        throw new \RuntimeException(sprintf('Cannot transition unknown import job %s.', $jobUuid));
      }
      throw new \LogicException(sprintf(
        'Refusing to transition import job %s from %s to %s — legal predecessors are: %s.',
        $jobUuid,
        $current->status->value,
        $to->value,
        implode(', ', array_map(static fn (ImportJobStatus $s): string => $s->value, $legalFrom)),
      ));
    }
  }

  /**
   * Loads the single row matching $requestId, or NULL.
   */
  private function loadByRequestId(string $requestId): ?ImportJob {
    $row = $this->database->connection()
      ->select(self::TABLE, 'j')
      ->fields('j')
      ->condition('request_id', $requestId)
      ->execute()
      ->fetchAssoc();
    return $row === FALSE || $row === NULL ? NULL : $this->hydrate($row);
  }

  /**
   * Builds an ImportJob value object from a raw DB row.
   */
  private function hydrate(array $row): ImportJob {
    $reportRaw = $row['report'] ?? NULL;
    $report = NULL;
    if (is_string($reportRaw) && $reportRaw !== '') {
      $decoded = json_decode($reportRaw, TRUE);
      if (is_array($decoded)) {
        $report = $decoded;
      }
    }
    return new ImportJob(
      jobUuid: (string) $row['job_uuid'],
      statusToken: (string) $row['status_token'],
      requestId: isset($row['request_id']) && $row['request_id'] !== NULL ? (string) $row['request_id'] : NULL,
      packageUri: (string) $row['package_uri'],
      packageSize: (int) $row['package_size'],
      packageSha256: (string) $row['package_sha256'],
      status: ImportJobStatus::from((string) $row['status']),
      attemptCount: (int) $row['attempt_count'],
      rollbackOnFailure: (int) $row['rollback_on_failure'] === 1,
      operatorUuid: isset($row['operator_uuid']) && $row['operator_uuid'] !== NULL ? (string) $row['operator_uuid'] : NULL,
      receivedByUid: isset($row['received_by_uid']) && $row['received_by_uid'] !== NULL ? (int) $row['received_by_uid'] : NULL,
      receivedAt: (int) $row['received_at'],
      startedAt: isset($row['started_at']) && $row['started_at'] !== NULL ? (int) $row['started_at'] : NULL,
      completedAt: isset($row['completed_at']) && $row['completed_at'] !== NULL ? (int) $row['completed_at'] : NULL,
      progressCurrent: (int) ($row['progress_current'] ?? 0),
      progressTotal: (int) ($row['progress_total'] ?? 0),
      report: $report,
      failureKind: isset($row['failure_kind']) && $row['failure_kind'] !== NULL ? (string) $row['failure_kind'] : NULL,
      note: isset($row['note']) && $row['note'] !== NULL ? (string) $row['note'] : NULL,
    );
  }

  /**
   * Generates a 256-bit hex status token.
   *
   * The token never appears in URLs or logs — caller passes it via
   * the X-Content-Graph-Status-Token header. Constant-time comparison
   * at the controller side prevents timing-based discovery.
   */
  private function generateStatusToken(): string {
    return bin2hex(random_bytes(32));
  }

}
