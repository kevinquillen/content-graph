<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import\Async;

use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Import\ApplyItemResult;
use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobConsumer;
use Drupal\content_graph\Import\Async\ImportJobFailureKind;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Import\ImportApplyReport;
use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the async consumer's claim → apply → transition lifecycle.
 *
 * Uses a stub applier rather than the real one — the consumer's
 * contract is "load + claim + apply + transition + cleanup," not
 * "actually apply a package." Stubbing the applier lets the tests
 * exercise every branch (success, failure, redelivery, missing zip)
 * deterministically without setting up real package fixtures.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportJobConsumerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'system',
    'user',
  ];

  /**
   * The import job store used to seed and inspect jobs.
   */
  private ImportJobStoreInterface $store;

  /**
   * The stub applier injected into the consumer.
   */
  private StubApplier $stubApplier;

  /**
   * The import job consumer under test.
   */
  private ImportJobConsumer $consumer;

  /**
   * Temporary directory holding parked import payloads.
   */
  private string $parkingDir;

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
    $this->stubApplier = new StubApplier();

    // Use the OS temp dir rather than $siteDirectory because the
    // latter is a vfs:// path under kernel tests; FileSystem::
    // realpath() doesn't resolve vfs:// URIs back to absolute
    // filesystem paths, so the consumer's "file exists" check
    // would fail spuriously.
    $this->parkingDir = sys_get_temp_dir() . '/cg-consumer-' . bin2hex(random_bytes(4));
    mkdir($this->parkingDir, 0775, TRUE);
    $this->consumer = new ImportJobConsumer(
      $this->store,
      $this->stubApplier,
      $this->container->get('file_system'),
      $this->container->get('logger.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (glob($this->parkingDir . '/*.zip') ?: [] as $f) {
      @unlink($f);
    }
    if (is_dir($this->parkingDir)) {
      @rmdir($this->parkingDir);
    }
    parent::tearDown();
  }

  /**
   * Happy path: queued job claimed, applied, marked completed.
   */
  public function testConsumeCompletesQueuedJob(): void {
    $job = $this->makeQueuedJobWithRealZip();
    $this->stubApplier->configureSuccess(['created' => 5, 'skipped' => 0]);

    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $final = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Completed, $final->status);
    $this->assertSame(5, $final->report['counts']['created']);
    $this->assertSame(0, $final->report['counts']['failed']);
    $this->assertFileDoesNotExist(
      $this->resolveParkingPath($job->packageUri),
      'Parked zip must be cleaned up on terminal transition.',
    );
  }

  /**
   * A plan that refused to apply is recorded as failed, not completed.
   *
   * The applier returns rather than throws when it declines — a blocking
   * plan status, a preflight finding — so the only signal is the report.
   * Marking every returned report complete made a refusal look exactly
   * like a success: the operator saw "completed", the site was unchanged,
   * and nothing anywhere said why.
   */
  public function testConsumeMarksBlockedPlanAsFailed(): void {
    $job = $this->makeQueuedJobWithRealZip();
    $this->stubApplier->configureRefusal('1 plan item(s) carry blocking status, including node:abc -> conflict');

    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $reloaded = $this->store->load($job->jobUuid);
    $this->assertSame(
      ImportJobStatus::Failed,
      $reloaded->status,
      'A plan that refused to apply is a failure, not a completion.',
    );
    $this->assertSame(
      ImportJobFailureKind::PreflightFailed->value,
      $reloaded->failureKind,
      'Nothing was written, so the refusal came before the apply.',
    );
    $this->assertStringContainsString(
      'conflict',
      $reloaded->report['abort_reason'] ?? '',
      'And the reason has to survive, or nothing anywhere says why.',
    );
  }

  /**
   * An apply that started and then aborted is a different failure.
   *
   * Started-but-unfinished means writes may have happened and been rolled
   * back, which has a different remedy from a plan that never ran.
   */
  public function testConsumeMarksAbortedApplyAsApplyError(): void {
    $job = $this->makeQueuedJobWithRealZip();
    $this->stubApplier->configureRefusal('Missing payload aborted apply.', started: TRUE);

    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $this->assertSame(
      ImportJobFailureKind::ApplyError->value,
      $this->store->load($job->jobUuid)->failureKind,
    );
  }

  /**
   * Apply throws → job marked failed with apply_error.
   */
  public function testConsumeMarksJobFailedOnApplyException(): void {
    $job = $this->makeQueuedJobWithRealZip();
    $this->stubApplier->configureThrow(new \RuntimeException('Synthetic apply failure for test.'));

    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $final = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $final->status);
    $this->assertSame('apply_error', $final->failureKind);
    $this->assertStringContainsString('Synthetic apply failure', $final->report['error']);
    $this->assertFileDoesNotExist(
      $this->resolveParkingPath($job->packageUri),
      'Parked zip must be cleaned up even on apply failure.',
    );
  }

  /**
   * Already-terminal job → consume returns without re-applying.
   *
   * Drupal Queue API can redeliver an item if the worker crashes
   * between processing and acknowledging. The consumer must
   * recognize a terminal job and skip rather than double-apply.
   */
  public function testConsumeIgnoresAlreadyTerminalJob(): void {
    $job = $this->makeQueuedJobWithRealZip();
    $this->store->markProcessing($job->jobUuid);
    $this->store->markComplete($job->jobUuid, ['counts' => ['created' => 1]]);

    $this->stubApplier->configureThrow(new \RuntimeException('Should never be called.'));
    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $still = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Completed, $still->status, 'Terminal status preserved.');
    $this->assertSame(0, $this->stubApplier->callCount, 'Applier must not be invoked for terminal jobs.');
  }

  /**
   * Already-processing job → markProcessing returns NULL, consumer skips.
   *
   * Two workers race for the same message; the first claims, the
   * second observes status=processing and returns without applying.
   */
  public function testConsumeIgnoresAlreadyProcessingJob(): void {
    $job = $this->makeQueuedJobWithRealZip();
    // First worker claims (without applying yet in the test).
    $this->store->markProcessing($job->jobUuid);

    $this->stubApplier->configureThrow(new \RuntimeException('Should never be called.'));
    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $still = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Processing, $still->status, 'First claim untouched.');
    $this->assertSame(0, $this->stubApplier->callCount);
  }

  /**
   * Missing parked zip → job marked failed (apply_error), apply not called.
   */
  public function testConsumeFailsCleanlyWhenParkedZipIsMissing(): void {
    $job = $this->makeQueuedJobWithRealZip();
    // Delete the zip out from under the consumer (simulates an
    // operator running rsync at the wrong moment, or disk cleanup).
    @unlink($this->resolveParkingPath($job->packageUri));

    $this->consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $final = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $final->status);
    $this->assertSame('apply_error', $final->failureKind);
    $this->assertStringContainsString('missing on disk', $final->report['error']);
    $this->assertSame(0, $this->stubApplier->callCount);
  }

  /**
   * Attempt count > maxAttempts → marked failed with attempts_exhausted.
   */
  public function testConsumeAbortsAfterMaxAttemptsExceeded(): void {
    $job = $this->makeQueuedJobWithRealZip();
    // Manually bump attempt_count past the threshold.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['attempt_count' => 99])
      ->condition('job_uuid', $job->jobUuid)
      ->execute();

    $this->stubApplier->configureThrow(new \RuntimeException('Should never be called.'));
    $consumer = new ImportJobConsumer(
      $this->store,
      $this->stubApplier,
      $this->container->get('file_system'),
      $this->container->get('logger.factory'),
      maxAttempts: 3,
    );
    $consumer->consume(new ImportPackageReceivedMessage($job->jobUuid));

    $final = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $final->status);
    $this->assertSame('attempts_exhausted', $final->failureKind);
    $this->assertSame(0, $this->stubApplier->callCount);
  }

  /**
   * Builds a queued job with a real parked zip file on disk.
   */
  private function makeQueuedJobWithRealZip(): ImportJob {
    $jobUuid = 'job-' . bin2hex(random_bytes(8));
    $zipPath = $this->parkingDir . '/' . $jobUuid . '.zip';
    file_put_contents($zipPath, 'PK-fake-zip-bytes');
    // The consumer resolves the URI via FileSystem::realpath, which
    // falls through to PHP's realpath() when no stream wrapper
    // claims the path — so we can use an absolute filesystem path
    // directly instead of fighting kernel-test private:// wiring.
    return $this->store->createOrReturnExisting(
      jobUuid: $jobUuid,
      packageUri: $zipPath,
      packageSize: filesize($zipPath),
      packageSha256: str_repeat('a', 64),
      requestId: NULL,
      rollbackOnFailure: TRUE,
      operatorUuid: 'op-test',
      receivedByUid: 1,
      note: NULL,
    );
  }

  /**
   * Returns the absolute path for a packageUri stored in the job row.
   */
  private function resolveParkingPath(string $packageUri): string {
    return $packageUri;
  }

}

/**
 * Test-only stub for ImportApplierInterface.
 *
 * Records invocations and produces configurable outcomes so the
 * consumer's behavior under each applier-result shape is testable
 * without setting up a real package zip and applier wiring.
 */
final class StubApplier implements ImportApplierInterface {

  /**
   * Number of times apply() has been invoked.
   */
  public int $callCount = 0;

  /**
   * Success counts keyed by status to embed in the produced report.
   */
  private ?array $reportCounts = NULL;

  /**
   * Throwable to raise from apply(), or NULL to succeed.
   */
  private ?\Throwable $throwOnApply = NULL;

  /**
   * Refusal to report from apply(), or NULL to succeed.
   *
   * @var array{reason: string, started: bool}|null
   */
  private ?array $refusal = NULL;

  /**
   * Configures apply() to succeed with the given report counts.
   */
  public function configureSuccess(array $reportCounts): void {
    $this->reportCounts = $reportCounts;
    $this->throwOnApply = NULL;
  }

  /**
   * Configures apply() to return a report that refused to apply.
   *
   * The applier returns rather than throws when a plan is blocked, so this
   * is the shape the consumer has to recognise as a failure.
   */
  public function configureRefusal(string $abortReason, bool $started = FALSE): void {
    $this->refusal = ['reason' => $abortReason, 'started' => $started];
    $this->reportCounts = NULL;
    $this->throwOnApply = NULL;
  }

  /**
   * Configures apply() to throw the given exception.
   */
  public function configureThrow(\Throwable $e): void {
    $this->throwOnApply = $e;
    $this->reportCounts = NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function apply(
    string $packagePath,
    ?string $operatorUuid = NULL,
    ?callable $progress = NULL,
    bool $rollbackOnFailure = TRUE,
  ): ImportApplyReport {
    $this->callCount++;
    if ($this->throwOnApply !== NULL) {
      throw $this->throwOnApply;
    }
    if ($this->refusal !== NULL) {
      return new ImportApplyReport(
        packageUuid: 'stub-package',
        started: $this->refusal['started'],
        completed: FALSE,
        items: [],
        warnings: [],
        abortReason: $this->refusal['reason'],
      );
    }
    // Build a real ImportApplyReport whose countsBySuccess() returns
    // what the test configured. The counts derive from items: a list
    // of synthetic ApplyItemResult entries, one per requested count.
    $items = [];
    $counts = $this->reportCounts ?? [];
    // phpcs:ignore DrupalPractice.CodeAnalysis.VariableAnalysis.UnusedVariable
    foreach (($counts['created'] ?? 0) > 0 ? range(1, $counts['created']) : [] as $_) {
      $items[] = new ApplyItemResult(
        entityType: 'node',
        uuid: 'item-' . bin2hex(random_bytes(4)),
        status: PlanItemStatus::Create,
        success: TRUE,
      );
    }
    // phpcs:ignore DrupalPractice.CodeAnalysis.VariableAnalysis.UnusedVariable
    foreach (($counts['skipped'] ?? 0) > 0 ? range(1, $counts['skipped']) : [] as $_) {
      $items[] = new ApplyItemResult(
        entityType: 'node',
        uuid: 'item-' . bin2hex(random_bytes(4)),
        status: PlanItemStatus::SkipIdentical,
        success: TRUE,
      );
    }
    return new ImportApplyReport(
      packageUuid: 'stub-package',
      started: TRUE,
      completed: TRUE,
      items: $items,
      warnings: [],
    );
  }

}
