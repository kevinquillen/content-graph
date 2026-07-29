<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import\Async;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves markProcessing()'s SELECT FOR UPDATE serializes real contention.
 *
 * ImportJobStoreTest covers the sequential equivalent ("a second call
 * observes the status already changed"). That does not exercise the row
 * lock itself: on SQLite there are no row locks, and a single connection
 * can never contend with itself.
 *
 * This test opens a SECOND, independent database connection to the same
 * test database, standing in for a second queue worker in another PHP
 * process. Worker B takes and holds the row lock; worker A (the store)
 * then attempts to claim the same job. A short innodb_lock_wait_timeout
 * turns A's block into a catchable timeout so the test cannot hang. A
 * throw proves the two claimants genuinely serialize on the lock rather
 * than both transitioning the job. Once B releases, A claims cleanly.
 *
 * MySQL / MariaDB only. Row-level FOR UPDATE locking is what is under
 * test; on SQLite the whole database serializes and the scenario is
 * meaningless, so the test skips.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportJobStoreConcurrencyTest extends KernelTestBase {

  private const SECOND_CONNECTION = 'content_graph_worker_b';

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
   * The exact connection the store issues its queries on.
   *
   * @var \Drupal\Core\Database\Connection
   */
  private $storeConnection;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->storeConnection = $this->container->get(GraphDatabaseInterface::class)->connection();
    if ($this->storeConnection->driver() !== 'mysql') {
      $this->markTestSkipped(sprintf(
        'Row-level FOR UPDATE contention is only meaningful on MySQL/MariaDB; the test driver is "%s".',
        $this->storeConnection->driver(),
      ));
    }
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
   * Two workers racing markProcessing serialize on the job row lock.
   */
  public function testConcurrentClaimSerializesOnRowLock(): void {
    $this->store->createOrReturnExisting(
      jobUuid: 'race-job',
      packageUri: 'private://content-graph/jobs/race.zip',
      packageSize: 1024,
      packageSha256: str_repeat('a', 64),
      requestId: NULL,
      rollbackOnFailure: TRUE,
      operatorUuid: NULL,
      receivedByUid: NULL,
      note: NULL,
    );

    // A second, independent connection to the same test database (same
    // prefix), standing in for a second queue worker's PHP process.
    $info = Database::getConnectionInfo('default')['default'];
    Database::addConnectionInfo(self::SECOND_CONNECTION, 'default', $info);
    $workerB = Database::getConnection('default', self::SECOND_CONNECTION);

    $lockHeldByB = $workerB->startTransaction();
    try {
      // Worker B claims and holds the row lock.
      $rowB = $workerB->select('content_graph_import_job', 'j')
        ->fields('j')
        ->condition('job_uuid', 'race-job')
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      $this->assertNotFalse($rowB, 'Worker B must see the queued job.');
      $this->assertSame(ImportJobStatus::Queued->value, $rowB['status']);

      // Worker A tries to claim the same row while B holds the lock. Bound
      // the wait so a genuine block surfaces as a catchable exception
      // instead of hanging the test.
      $this->storeConnection->query('SET SESSION innodb_lock_wait_timeout = 1');
      $blocked = FALSE;
      try {
        $this->store->markProcessing('race-job');
      }
      catch (\Throwable) {
        $blocked = TRUE;
      }
      $this->assertTrue(
        $blocked,
        'The second claimant must block on B row lock and time out, not claim the job concurrently.',
      );

      // The job is still queued: neither worker transitioned it while B
      // held the lock (B only read; A timed out and rolled back).
      $status = $workerB->select('content_graph_import_job', 'j')
        ->fields('j', ['status'])
        ->condition('job_uuid', 'race-job')
        ->execute()
        ->fetchField();
      $this->assertSame(ImportJobStatus::Queued->value, $status);
    }
    finally {
      // Release B's lock by ending its transaction.
      unset($lockHeldByB);
    }

    // With the lock released, A claims cleanly and transitions the job.
    $this->storeConnection->query('SET SESSION innodb_lock_wait_timeout = 50');
    $claimed = $this->store->markProcessing('race-job');
    $this->assertNotNull($claimed, 'Once the lock is free, the claim succeeds.');
    $this->assertSame(ImportJobStatus::Processing, $claimed->status);
    $this->assertSame(1, $claimed->attemptCount);

    Database::removeConnection(self::SECOND_CONNECTION);
  }

}
