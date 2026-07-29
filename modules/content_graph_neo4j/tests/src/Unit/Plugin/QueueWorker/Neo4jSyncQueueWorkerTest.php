<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_neo4j\Unit\Plugin\QueueWorker;

use Drupal\content_graph_neo4j\Neo4jSyncInterface;
use Drupal\content_graph_neo4j\Plugin\QueueWorker\Neo4jSyncQueueWorker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the Neo4j sync queue worker.
 *
 * Verifies item routing (sync vs delete), malformed-item tolerance,
 * and that sync exceptions don't escape (the worker swallows so a
 * bad item doesn't poison the queue).
 */
#[Group('content_graph_neo4j')]
final class Neo4jSyncQueueWorkerTest extends TestCase {

  /**
   * Mocked sync service the worker delegates to.
   */
  private Neo4jSyncInterface $sync;

  /**
   * Mocked logger used to assert failure logging.
   */
  private LoggerInterface $logger;

  /**
   * The queue worker under test.
   */
  private Neo4jSyncQueueWorker $worker;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->sync = $this->createMock(Neo4jSyncInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->worker = new Neo4jSyncQueueWorker(
      [],
      'content_graph_neo4j_sync',
      [],
      $this->sync,
      $this->logger,
    );
  }

  /**
   * Routes `op: sync` items to Neo4jSync::syncEntity().
   */
  public function testSyncItemRoutesToSyncEntity(): void {
    $this->sync->expects($this->once())
      ->method('syncEntity')
      ->with('node', 'abc-uuid');
    $this->sync->expects($this->never())->method('deleteEntity');

    $this->worker->processItem([
      'op' => 'sync',
      'entity_type' => 'node',
      'uuid' => 'abc-uuid',
    ]);
  }

  /**
   * Routes `op: delete` items to Neo4jSync::deleteEntity().
   */
  public function testDeleteItemRoutesToDeleteEntity(): void {
    $this->sync->expects($this->never())->method('syncEntity');
    $this->sync->expects($this->once())
      ->method('deleteEntity')
      ->with('media', 'media-uuid');

    $this->worker->processItem([
      'op' => 'delete',
      'entity_type' => 'media',
      'uuid' => 'media-uuid',
    ]);
  }

  /**
   * Malformed items are logged and skipped — never crash the worker.
   */
  public function testMalformedItemIsLoggedAndSkipped(): void {
    $this->logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('Skipping malformed'));
    $this->sync->expects($this->never())->method('syncEntity');
    $this->sync->expects($this->never())->method('deleteEntity');

    $this->worker->processItem(['op' => 'sync']);
  }

  /**
   * Unknown op codes log a warning instead of attempting either method.
   */
  public function testUnknownOpIsLogged(): void {
    $this->logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('Unknown Neo4j sync op'));
    $this->sync->expects($this->never())->method('syncEntity');
    $this->sync->expects($this->never())->method('deleteEntity');

    $this->worker->processItem([
      'op' => 'mystery',
      'entity_type' => 'node',
      'uuid' => 'x',
    ]);
  }

  /**
   * Sync exceptions are swallowed and logged so the queue keeps moving.
   */
  public function testSyncExceptionIsLoggedAndSwallowed(): void {
    $this->sync->method('syncEntity')->willThrowException(
      new \RuntimeException('Neo4j unreachable'),
    );
    $this->logger->expects($this->once())
      ->method('error')
      ->with($this->stringContains('Neo4j sync failed'));

    // Expectation: no exception escapes processItem().
    $this->worker->processItem([
      'op' => 'sync',
      'entity_type' => 'node',
      'uuid' => 'flaky-uuid',
    ]);
  }

}
