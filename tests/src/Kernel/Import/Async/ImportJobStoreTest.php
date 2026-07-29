<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import\Async;

use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobFailureKind;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the ImportJobStore's state machine and dedup guarantees.
 *
 * The store is the single chokepoint for the content_graph_import_job
 * table, so this test exhausts its public contract: legal transitions
 * land, illegal transitions throw, request_id dedup returns the
 * existing row, terminal jobs cannot be re-mutated, and recovery
 * helpers (purge, stale-processing) target the right rows.
 *
 * True multi-process concurrency (two workers racing for the same
 * markProcessing call) isn't exercised here — SELECT FOR UPDATE is
 * tested implicitly via sequential calls that simulate the same
 * "second worker observes status changed" outcome the row lock
 * guarantees under contention.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportJobStoreTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'system',
    'user',
  ];

  /**
   * The import job store under test.
   */
  private ImportJobStoreInterface $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
      'content_graph_import_job',
    ]);
    $this->store = $this->container->get(ImportJobStoreInterface::class);
  }

  /**
   * CreateOrReturnExisting inserts a queued job with a fresh uuid + token.
   */
  public function testCreateProducesQueuedJobWithFreshIdentity(): void {
    $job = $this->store->createOrReturnExisting(
      jobUuid: 'caller-uuid-1',
      packageUri: 'private://content-graph/jobs/foo.zip',
      packageSize: 1024,
      packageSha256: str_repeat('a', 64),
      requestId: NULL,
      rollbackOnFailure: TRUE,
      operatorUuid: 'op-1',
      receivedByUid: 1,
      note: 'first push',
    );

    $this->assertSame('caller-uuid-1', $job->jobUuid, 'Caller-supplied uuid is recorded as-is.');
    $this->assertNotEmpty($job->jobUuid);
    $this->assertSame(64, strlen($job->statusToken), 'Status token is 256-bit hex.');
    $this->assertNull($job->requestId);
    $this->assertSame(ImportJobStatus::Queued, $job->status);
    $this->assertSame(0, $job->attemptCount);
    $this->assertSame('first push', $job->note);
    $this->assertTrue($job->rollbackOnFailure);
    $this->assertNull($job->startedAt);
    $this->assertNull($job->completedAt);
    $this->assertFalse($job->isTerminal());
  }

  /**
   * Two POSTs with the same request_id resolve to one row.
   *
   * The second call returns the first call's job — same uuid, same
   * status_token. No duplicate row.
   */
  public function testRequestIdDeduplicatesConcurrentSubmissions(): void {
    $first = $this->store->createOrReturnExisting(
      jobUuid: 'first-attempt-uuid',
      packageUri: 'private://content-graph/jobs/a.zip',
      packageSize: 100,
      packageSha256: str_repeat('1', 64),
      requestId: 'editor-click-123',
      rollbackOnFailure: TRUE,
      operatorUuid: 'op-1',
      receivedByUid: 1,
      note: NULL,
    );

    // Editor double-clicks — second POST arrives before the first
    // 202 was processed. Same request_id → same job returned. The
    // second caller generated a DIFFERENT job_uuid in flight but
    // the store returns the original winner's row, so the caller
    // can detect the dedup by comparing returned uuid to its own.
    $second = $this->store->createOrReturnExisting(
      jobUuid: 'second-attempt-uuid',
      packageUri: 'private://content-graph/jobs/b.zip',
      packageSize: 200,
      packageSha256: str_repeat('2', 64),
      requestId: 'editor-click-123',
      rollbackOnFailure: TRUE,
      operatorUuid: 'op-1',
      receivedByUid: 1,
      note: 'duplicate',
    );

    $this->assertSame($first->jobUuid, $second->jobUuid, 'request_id collision returns the existing job uuid.');
    $this->assertNotSame('second-attempt-uuid', $second->jobUuid, 'Caller can detect dedup by uuid mismatch.');
    $this->assertSame($first->statusToken, $second->statusToken, 'Existing token returned; no new token minted.');
    $this->assertSame(100, $second->packageSize, 'Existing row\'s fields are preserved; second POST does NOT overwrite.');
  }

  /**
   * NULL request_id opts out of dedup; every call creates a new job.
   */
  public function testNullRequestIdAllowsMultipleJobs(): void {
    $first = $this->makeQueuedJob();
    $second = $this->makeQueuedJob();
    $this->assertNotSame($first->jobUuid, $second->jobUuid);
  }

  /**
   * Loading an unknown uuid returns NULL.
   */
  public function testLoadReturnsNullForUnknownUuid(): void {
    $this->assertNull($this->store->load('does-not-exist'));
  }

  /**
   * MarkProcessing transitions queued → processing and bumps attempts.
   */
  public function testMarkProcessingClaimsQueuedJob(): void {
    $job = $this->makeQueuedJob();
    $claimed = $this->store->markProcessing($job->jobUuid);

    $this->assertNotNull($claimed);
    $this->assertSame(ImportJobStatus::Processing, $claimed->status);
    $this->assertSame(1, $claimed->attemptCount);
    $this->assertNotNull($claimed->startedAt);
    $this->assertSame(0, $claimed->progressCurrent);
    $this->assertSame(0, $claimed->progressTotal);
  }

  /**
   * Second markProcessing on the same job returns NULL.
   *
   * Sequential equivalent of "second worker observes status changed
   * and short-circuits" — the SELECT FOR UPDATE row lock guarantees
   * the same outcome under real concurrency. The store's contract
   * is that a non-queued status is never re-transitioned, regardless
   * of how many callers race.
   */
  public function testMarkProcessingRefusesAlreadyClaimedJob(): void {
    $job = $this->makeQueuedJob();
    $first = $this->store->markProcessing($job->jobUuid);
    $this->assertNotNull($first);

    $second = $this->store->markProcessing($job->jobUuid);
    $this->assertNull($second, 'Already-claimed job must not be re-transitioned.');

    // The original attempt_count must NOT have been bumped twice.
    $reloaded = $this->store->load($job->jobUuid);
    $this->assertSame(1, $reloaded->attemptCount);
  }

  /**
   * MarkProcessing on an unknown uuid returns NULL without throwing.
   */
  public function testMarkProcessingReturnsNullForUnknownJob(): void {
    $this->assertNull($this->store->markProcessing('not-a-real-uuid'));
  }

  /**
   * Complete + Failed are legal terminals from processing.
   */
  public function testProcessingJobCanTransitionToCompleted(): void {
    $job = $this->makeQueuedJob();
    $this->store->markProcessing($job->jobUuid);
    $this->store->markComplete($job->jobUuid, ['counts' => ['created' => 5]]);

    $final = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Completed, $final->status);
    $this->assertTrue($final->isTerminal());
    $this->assertNotNull($final->completedAt);
    $this->assertSame(['counts' => ['created' => 5]], $final->report);
  }

  /**
   * MarkFailed accepts either queued (preflight) or processing (apply) origin.
   */
  public function testMarkFailedAcceptsQueuedAndProcessingPredecessors(): void {
    $queuedJob = $this->makeQueuedJob();
    $this->store->markFailed(
      $queuedJob->jobUuid,
      ImportJobFailureKind::PreflightFailed,
      NULL,
      'Missing module on target.',
    );
    $afterPreflight = $this->store->load($queuedJob->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $afterPreflight->status);
    $this->assertSame('preflight_failed', $afterPreflight->failureKind);

    $processingJob = $this->makeQueuedJob();
    $this->store->markProcessing($processingJob->jobUuid);
    $this->store->markFailed(
      $processingJob->jobUuid,
      ImportJobFailureKind::ApplyError,
      ['counts' => ['failed' => 3]],
      'Three entities exploded.',
    );
    $afterApply = $this->store->load($processingJob->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $afterApply->status);
    $this->assertSame('apply_error', $afterApply->failureKind);
    $this->assertSame(3, $afterApply->report['counts']['failed']);
    $this->assertSame('Three entities exploded.', $afterApply->report['error']);
  }

  /**
   * Terminal jobs reject any further transition with a LogicException.
   */
  public function testTerminalJobsAreImmutable(): void {
    $job = $this->makeQueuedJob();
    $this->store->markProcessing($job->jobUuid);
    $this->store->markComplete($job->jobUuid, ['counts' => ['created' => 1]]);

    $this->expectException(\LogicException::class);
    $this->store->markFailed(
      $job->jobUuid,
      ImportJobFailureKind::ApplyError,
      NULL,
      'Should not be allowed.',
    );
  }

  /**
   * Skipping the processing state with markComplete is rejected.
   */
  public function testCannotSkipQueuedToCompleted(): void {
    $job = $this->makeQueuedJob();
    $this->expectException(\LogicException::class);
    $this->store->markComplete($job->jobUuid, []);
  }

  /**
   * UpdateProgress only writes when the job is in processing.
   *
   * Queued and terminal jobs ignore progress writes — the applier's
   * progress callback can fire spuriously without poisoning a
   * terminal job's report.
   */
  public function testUpdateProgressOnlyAppliesToProcessingJobs(): void {
    $queuedJob = $this->makeQueuedJob();
    $this->store->updateProgress($queuedJob->jobUuid, 5, 10);
    $still = $this->store->load($queuedJob->jobUuid);
    $this->assertSame(0, $still->progressCurrent, 'Queued job ignores progress updates.');

    $this->store->markProcessing($queuedJob->jobUuid);
    $this->store->updateProgress($queuedJob->jobUuid, 5, 10);
    $during = $this->store->load($queuedJob->jobUuid);
    $this->assertSame(5, $during->progressCurrent);
    $this->assertSame(10, $during->progressTotal);

    $this->store->markComplete($queuedJob->jobUuid, []);
    $this->store->updateProgress($queuedJob->jobUuid, 99, 99);
    $after = $this->store->load($queuedJob->jobUuid);
    $this->assertSame(5, $after->progressCurrent, 'Completed job preserves final progress.');
  }

  /**
   * CancelQueued succeeds for queued jobs, fails for processing/terminal.
   */
  public function testCancelQueuedOnlyAffectsQueuedJobs(): void {
    $queuedJob = $this->makeQueuedJob();
    $this->assertTrue($this->store->cancelQueued($queuedJob->jobUuid));

    $cancelled = $this->store->load($queuedJob->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $cancelled->status);
    $this->assertSame('cancelled', $cancelled->failureKind);

    $processingJob = $this->makeQueuedJob();
    $this->store->markProcessing($processingJob->jobUuid);
    $this->assertFalse(
      $this->store->cancelQueued($processingJob->jobUuid),
      'Processing jobs cannot be cancelled (v1 contract).',
    );
  }

  /**
   * PurgeOlderThan deletes terminal rows past the cutoff only.
   */
  public function testPurgeRemovesOldTerminalRows(): void {
    $oldJob = $this->makeQueuedJob();
    $this->store->markProcessing($oldJob->jobUuid);
    $this->store->markComplete($oldJob->jobUuid, ['counts' => ['skipped' => 1]]);
    // Backdate completed_at so it falls past the cutoff.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['completed_at' => 100])
      ->condition('job_uuid', $oldJob->jobUuid)
      ->execute();

    $recentJob = $this->makeQueuedJob();
    $this->store->markProcessing($recentJob->jobUuid);
    $this->store->markComplete($recentJob->jobUuid, []);

    $activeJob = $this->makeQueuedJob();

    $purged = $this->store->purgeOlderThan(3600);

    $this->assertCount(1, $purged);
    $this->assertSame($oldJob->jobUuid, $purged[0]->jobUuid, 'Returned job carries package_uri so caller can clean disk.');
    $this->assertNull($this->store->load($oldJob->jobUuid), 'Old completed row purged.');
    $this->assertNotNull($this->store->load($recentJob->jobUuid), 'Recent completed row retained.');
    $this->assertNotNull($this->store->load($activeJob->jobUuid), 'Non-terminal row never purged.');
  }

  /**
   * MarkStaleProcessingAsFailed flips long-running processing rows.
   */
  public function testStaleProcessingFlipsToFailed(): void {
    $stuckJob = $this->makeQueuedJob();
    $this->store->markProcessing($stuckJob->jobUuid);
    // Backdate started_at so it appears stuck for > 60 seconds.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['started_at' => 1])
      ->condition('job_uuid', $stuckJob->jobUuid)
      ->execute();

    $freshJob = $this->makeQueuedJob();
    $this->store->markProcessing($freshJob->jobUuid);

    $flipped = $this->store->markStaleProcessingAsFailed(60);

    $this->assertCount(1, $flipped);
    $this->assertSame($stuckJob->jobUuid, $flipped[0]->jobUuid);
    $this->assertSame(
      ImportJobStatus::Failed,
      $flipped[0]->status,
      'Returned job reflects post-update state (Failed), not the original Processing state.',
    );
    $this->assertSame('stale_processing', $flipped[0]->failureKind);

    $afterStuck = $this->store->load($stuckJob->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $afterStuck->status);
    $this->assertSame('stale_processing', $afterStuck->failureKind);

    $afterFresh = $this->store->load($freshJob->jobUuid);
    $this->assertSame(ImportJobStatus::Processing, $afterFresh->status);
  }

  /**
   * Rejects a report containing non-UTF8 bytes at the terminal transition.
   *
   * A JsonException is raised rather than silently writing an empty or
   * false column. The store's contract is that the report column is
   * either NULL or valid JSON, so the caller is expected to sanitize
   * before retry.
   */
  public function testInvalidReportRaisesJsonExceptionInsteadOfSilentLoss(): void {
    $job = $this->makeQueuedJob();
    $this->store->markProcessing($job->jobUuid);

    $reportWithBinaryBytes = ['raw' => "\xB1\x31invalid"];
    $this->expectException(\JsonException::class);
    $this->store->markComplete($job->jobUuid, $reportWithBinaryBytes);
  }

  /**
   * ListForOperator returns operator's jobs newest-first.
   */
  public function testListForOperatorOrdersNewestFirst(): void {
    $a = $this->makeQueuedJob('op-A');
    $b = $this->makeQueuedJob('op-A');
    $c = $this->makeQueuedJob('op-B');
    // Backdate $a so newest-first is deterministic regardless of
    // sub-second ordering at create time.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['received_at' => 100])
      ->condition('job_uuid', $a->jobUuid)
      ->execute();

    $aRows = $this->store->listForOperator('op-A');
    $this->assertCount(2, $aRows);
    $this->assertSame($b->jobUuid, $aRows[0]->jobUuid, 'Newest first');
    $this->assertSame($a->jobUuid, $aRows[1]->jobUuid);

    $bRows = $this->store->listForOperator('op-B');
    $this->assertCount(1, $bRows);
    $this->assertSame($c->jobUuid, $bRows[0]->jobUuid);
  }

  /**
   * Helper: creates a fresh queued job with sensible defaults.
   */
  private function makeQueuedJob(string $operatorUuid = 'op-test'): ImportJob {
    $jobUuid = 'job-' . bin2hex(random_bytes(8));
    return $this->store->createOrReturnExisting(
      jobUuid: $jobUuid,
      packageUri: 'private://content-graph/jobs/' . $jobUuid . '.zip',
      packageSize: 1024,
      packageSha256: str_repeat('a', 64),
      requestId: NULL,
      rollbackOnFailure: TRUE,
      operatorUuid: $operatorUuid,
      receivedByUid: 1,
      note: NULL,
    );
  }

}
