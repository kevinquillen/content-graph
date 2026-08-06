<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import\Async;

use Drupal\content_graph\Import\Async\AsyncImportRetentionService;
use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the cron-driven retention + stale recovery pipeline.
 *
 * Each test sets up a specific pre-state (terminal-aged row, stuck-
 * processing row, orphan-on-disk row) then runs one retention pass
 * and asserts the post-state on both the DB and the filesystem.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class AsyncImportRetentionServiceTest extends KernelTestBase {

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
   * The retention service under test.
   */
  private AsyncImportRetentionService $retention;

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
    $this->installConfig(['content_graph']);
    $this->parkingDir = sys_get_temp_dir() . '/cg-retention-' . bin2hex(random_bytes(4));
    mkdir($this->parkingDir, 0775, TRUE);
    $this->store = $this->container->get(ImportJobStoreInterface::class);
    $this->retention = $this->container->get('content_graph.import.async.retention');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (glob($this->parkingDir . '/*') ?: [] as $f) {
      @unlink($f);
    }
    if (is_dir($this->parkingDir)) {
      @rmdir($this->parkingDir);
    }
    parent::tearDown();
  }

  /**
   * Stuck-processing job → flipped to failed + zip deleted.
   */
  public function testRetentionRecoversStuckProcessingJob(): void {
    $job = $this->makeQueuedJobWithZip();
    $this->store->markProcessing($job->jobUuid);
    // Backdate started_at well past the stale threshold.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['started_at' => 1])
      ->condition('job_uuid', $job->jobUuid)
      ->execute();

    $stats = $this->retention->run();

    $this->assertSame(1, $stats['stale_recovered']);
    $this->assertSame(0, $stats['purged']);
    $final = $this->store->load($job->jobUuid);
    $this->assertSame(ImportJobStatus::Failed, $final->status);
    $this->assertSame('stale_processing', $final->failureKind);
    $this->assertFileDoesNotExist(
      $job->packageUri,
      'Stuck job\'s parked zip must be deleted to free disk.',
    );
  }

  /**
   * Terminal job older than retention → row purged.
   */
  public function testRetentionPurgesAgedTerminalJob(): void {
    $job = $this->makeQueuedJobWithZip();
    $this->store->markProcessing($job->jobUuid);
    $this->store->markComplete($job->jobUuid, ['counts' => ['created' => 1]]);
    // Worker normally deletes the zip; simulate a clean run by
    // removing it ourselves.
    @unlink($job->packageUri);
    // Backdate completed_at past retention.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['completed_at' => 100])
      ->condition('job_uuid', $job->jobUuid)
      ->execute();

    $stats = $this->retention->run();

    $this->assertSame(1, $stats['purged']);
    $this->assertNull($this->store->load($job->jobUuid), 'Row deleted after retention.');
  }

  /**
   * Retention 0 keeps the row permanently and still sweeps the package.
   *
   * The import history is an audit trail — what arrived, when, from whom,
   * and why it failed — and answering "why did that fail last quarter"
   * needs the row, not the package. So 0 means never delete the row while
   * the zip keeps its own expiry.
   *
   * Read without `?:` for exactly this reason: 0 is a meaningful value,
   * and treating it as absent silently reinstated the 30-day default, so
   * "keep forever" could not be expressed at all.
   */
  public function testRetentionZeroKeepsRowsButStillSweepsPackages(): void {
    $this->config('content_graph.async')->set('job_retention_seconds', 0)->save();

    $job = $this->makeQueuedJobWithZip();
    $this->store->markProcessing($job->jobUuid);
    $this->store->markComplete($job->jobUuid, ['counts' => ['created' => 1]]);
    $this->assertFileExists($job->packageUri, 'Precondition: the package is still on disk.');

    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['completed_at' => 100])
      ->condition('job_uuid', $job->jobUuid)
      ->execute();

    $stats = $this->retention->run();

    $this->assertSame(0, $stats['purged'], 'Nothing is purged when history is kept.');
    $this->assertNotNull(
      $this->store->load($job->jobUuid),
      'The audit trail has to survive, which is the whole point of 0.',
    );
    $this->assertFileDoesNotExist(
      $job->packageUri,
      'The package is still swept: it is the bulk on disk and not what a failure reason needs.',
    );
  }

  /**
   * Active queued/processing jobs are untouched in a normal pass.
   */
  public function testRetentionLeavesActiveJobsAlone(): void {
    $queued = $this->makeQueuedJobWithZip();
    $recent = $this->makeQueuedJobWithZip();
    $this->store->markProcessing($recent->jobUuid);

    $stats = $this->retention->run();

    $this->assertSame(0, $stats['stale_recovered']);
    $this->assertSame(0, $stats['purged']);
    $this->assertSame(ImportJobStatus::Queued, $this->store->load($queued->jobUuid)->status);
    $this->assertSame(ImportJobStatus::Processing, $this->store->load($recent->jobUuid)->status);
  }

  /**
   * Custom retention/stale windows from config are honored.
   */
  public function testRetentionRespectsCustomWindows(): void {
    $this->container->get('config.factory')
      ->getEditable('content_graph.async')
      ->set('processing_stale_seconds', 30)
      ->set('job_retention_seconds', 60)
      ->save();

    $stuck = $this->makeQueuedJobWithZip();
    $this->store->markProcessing($stuck->jobUuid);
    // started_at = now - 100 → past the 30s threshold.
    $this->container->get('content_graph.database')->connection()
      ->update('content_graph_import_job')
      ->fields(['started_at' => time() - 100])
      ->condition('job_uuid', $stuck->jobUuid)
      ->execute();

    $stats = $this->retention->run();
    $this->assertSame(1, $stats['stale_recovered']);
  }

  /**
   * Builds a queued job with a real zip on disk.
   */
  private function makeQueuedJobWithZip(): ImportJob {
    $jobUuid = 'job-' . bin2hex(random_bytes(8));
    $zipPath = $this->parkingDir . '/' . $jobUuid . '.zip';
    file_put_contents($zipPath, 'PK-fake-bytes');
    return $this->store->createOrReturnExisting(
      jobUuid: $jobUuid,
      packageUri: $zipPath,
      packageSize: filesize($zipPath),
      packageSha256: str_repeat('a', 64),
      requestId: NULL,
      rollbackOnFailure: TRUE,
      operatorUuid: 'op-retention-test',
      receivedByUid: 1,
      note: NULL,
    );
  }

}
