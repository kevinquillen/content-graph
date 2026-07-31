<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\ContentGraphManagerInterface;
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
    // Saves index inline now, so the queue path is opt-in for the bulk
    // callers that want it. Deferring is what this test is about: the
    // worker still has to drain whatever those callers enqueue.
    $this->container->get(ContentGraphManagerInterface::class)->setDeferred(TRUE);

    $author = User::create(['name' => 'queue author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'queue node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();

    // Deferred, so the hook queued the work instead of indexing it. Scoped
    // to this node: setUp() saves config entities before deferral is on,
    // and those index inline, so the table is not empty.
    $queue = $this->container->get('queue')->get('content_graph_index');
    $this->assertGreaterThan(0, $queue->numberOfItems());
    $this->assertSame(0, $this->rowsForNode($node), 'The node must not be indexed until the queue runs.');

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
    // A delta, not an absolute count: saves elsewhere in this class index
    // inline, so the table is not guaranteed empty. What matters is that a
    // bad payload neither throws nor writes.
    $before = $this->countRows('content_graph_entity');

    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('content_graph_index');
    $worker->processItem(['op' => 'upsert']);
    $worker->processItem('not an array');

    $this->assertSame($before, $this->countRows('content_graph_entity'));
  }

  /**
   * Counts index rows for one node.
   *
   * @param \Drupal\node\Entity\Node $node
   *   The node to count rows for.
   *
   * @return int
   *   The number of projection rows recorded for that node.
   */
  private function rowsForNode(Node $node): int {
    return (int) $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', 'node')
      ->condition('uuid', (string) $node->uuid())
      ->countQuery()
      ->execute()
      ->fetchField();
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
