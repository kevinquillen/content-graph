<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_arangodb\Unit\Plugin\QueueWorker;

use Drupal\content_graph_arangodb\ArangoDbSyncInterface;
use Drupal\content_graph_arangodb\Plugin\QueueWorker\ArangoDbSyncQueueWorker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the ArangoDB sync queue worker.
 *
 * Same shape as the Neo4j submodule's queue-worker test: verifies
 * item routing, malformed-item tolerance, and exception isolation.
 */
#[Group('content_graph_arangodb')]
final class ArangoDbSyncQueueWorkerTest extends TestCase {

  /**
   * Mocked ArangoDB sync service.
   */
  private ArangoDbSyncInterface $sync;

  /**
   * Mocked logger.
   */
  private LoggerInterface $logger;

  /**
   * The queue worker under test.
   */
  private ArangoDbSyncQueueWorker $worker;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->sync = $this->createMock(ArangoDbSyncInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->worker = new ArangoDbSyncQueueWorker(
      [],
      'content_graph_arangodb_sync',
      [],
      $this->sync,
      $this->logger,
    );
  }

  /**
   * Tests that a sync op routes to syncEntity().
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
   * Tests that a delete op routes to deleteEntity().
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
   * Tests that a malformed item is logged and skipped.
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
   * Tests that an unknown op is logged.
   */
  public function testUnknownOpIsLogged(): void {
    $this->logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('Unknown ArangoDB sync op'));
    $this->sync->expects($this->never())->method('syncEntity');
    $this->sync->expects($this->never())->method('deleteEntity');

    $this->worker->processItem([
      'op' => 'mystery',
      'entity_type' => 'node',
      'uuid' => 'x',
    ]);
  }

  /**
   * Tests that a sync exception is logged and swallowed.
   */
  public function testSyncExceptionIsLoggedAndSwallowed(): void {
    $this->sync->method('syncEntity')->willThrowException(
      new \RuntimeException('ArangoDB unreachable'),
    );
    $this->logger->expects($this->once())
      ->method('error')
      ->with($this->stringContains('ArangoDB sync failed'));

    $this->worker->processItem([
      'op' => 'sync',
      'entity_type' => 'node',
      'uuid' => 'flaky-uuid',
    ]);
  }

}
