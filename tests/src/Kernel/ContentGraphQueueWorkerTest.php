<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the queue worker that processes entity hook upserts.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ContentGraphQueueWorkerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Entity insert must enqueue an upsert that the worker can process.
   */
  public function testEntityInsertEnqueuesUpsertProcessedByWorker(): void {
    $author = User::create(['name' => 'queue author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'queue node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();

    // The entity_insert hook should have queued items but not indexed yet.
    $queue = $this->container->get('queue')->get('content_graph_index');
    $this->assertGreaterThan(0, $queue->numberOfItems());
    $this->assertSame('0', $this->countRows('content_graph_entity'));

    $this->processQueue();

    $count = (int) $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', 'node')
      ->condition('uuid', $node->uuid())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(1, $count);
  }

  /**
   * Entity delete must enqueue a tombstone the worker translates to deleted=1.
   */
  public function testEntityDeleteMarksGraphRowAsDeleted(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'tombstone node',
      'status' => 1,
    ]);
    $node->save();
    $this->processQueue();
    $uuid = $node->uuid();

    $node->delete();
    $this->processQueue();

    $row = $this->container->get('database')->select('content_graph_entity', 'e')
      ->fields('e', ['deleted'])
      ->condition('entity_type', 'node')
      ->condition('uuid', $uuid)
      ->execute()
      ->fetchAssoc();
    $this->assertSame('1', (string) $row['deleted']);
  }

  /**
   * The worker must swallow a bad payload without throwing.
   */
  public function testProcessItemIgnoresMalformedPayload(): void {
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('content_graph_index');
    $worker->processItem(['op' => 'upsert']);
    $worker->processItem('not an array');
    $this->assertSame('0', $this->countRows('content_graph_entity'));
  }

  /**
   * Drains the content_graph_index queue with the registered worker.
   */
  private function processQueue(): void {
    $queue = $this->container->get('queue')->get('content_graph_index');
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('content_graph_index');
    while ($item = $queue->claimItem()) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
  }

  /**
   * Counts rows in a graph table.
   */
  private function countRows(string $table): string {
    return (string) $this->container->get('database')->select($table, 't')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
