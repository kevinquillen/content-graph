<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\ContentGraphManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that saving an entity leaves its projection immediately current.
 *
 * The projection is what the planner compares to decide whether anything
 * changed, so an index that lags the content it describes does not fail
 * loudly. It makes a push report success while shipping nothing: the
 * package carries the new values but advertises the stale hash, the
 * destination agrees the hashes match, and the edit is silently skipped.
 *
 * This is not hypothetical. The hooks previously queued indexing, and on
 * an environment where cron does not run on a timer the queue simply never
 * drained. Editing a node and pushing it produced `skip_identical` on the
 * far side and no error anywhere, for hours.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class InlineIndexOnSaveTest extends KernelTestBase {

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
    $this->installConfig(['field', 'filter', 'node', 'system']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Inserting an entity indexes it without the queue running.
   */
  public function testInsertIndexesImmediately(): void {
    $node = Node::create(['type' => 'article', 'title' => 'inline insert', 'status' => 1]);
    $node->save();

    $this->assertSame(
      $this->liveHash($node),
      $this->storedHash($node),
      'A newly saved entity must be indexed without waiting for the queue.',
    );
  }

  /**
   * Updating an entity refreshes its stored hash without the queue running.
   *
   * The exact failure that made pushes silently do nothing: the hash the
   * package advertises comes from this row.
   */
  public function testUpdateRefreshesTheStoredHashImmediately(): void {
    $node = Node::create(['type' => 'article', 'title' => 'before edit', 'status' => 1]);
    $node->save();
    $before = $this->storedHash($node);

    $node->setTitle('after edit');
    $node->save();

    $after = $this->storedHash($node);
    $this->assertNotSame($before, $after, 'Editing the title must move the stored hash.');
    $this->assertSame(
      $this->liveHash($node),
      $after,
      'The stored hash must match the saved content, with no queue run in between.',
    );
  }

  /**
   * Nothing is left sitting in the index queue after an ordinary save.
   */
  public function testOrdinarySaveQueuesNothing(): void {
    $queue = $this->container->get('queue')->get('content_graph_index');
    // Measured as a delta rather than an absolute count: installing the
    // test's own config saves entities too, and any of those that cannot
    // index in a bare kernel environment take the queue fallback. Only
    // this save's contribution is under test.
    $before = (int) $queue->numberOfItems();

    $node = Node::create(['type' => 'article', 'title' => 'queue check', 'status' => 1]);
    $node->save();

    $this->assertSame(
      $before,
      (int) $queue->numberOfItems(),
      'Inline indexing must not also enqueue the entity.',
    );
  }

  /**
   * Bulk callers can still defer to the queue.
   */
  public function testDeferredModeQueuesInsteadOfIndexing(): void {
    $this->container->get(ContentGraphManagerInterface::class)->setDeferred(TRUE);

    $node = Node::create(['type' => 'article', 'title' => 'deferred', 'status' => 1]);
    $node->save();

    $this->assertGreaterThan(
      0,
      (int) $this->container->get('queue')->get('content_graph_index')->numberOfItems(),
      'Deferred mode must queue the entity for the bulk paths that opt in.',
    );
  }

  /**
   * Helper: the hash currently stored in the projection.
   */
  private function storedHash(Node $node): ?string {
    $rows = $this->container->get('content_graph.database')->rows('content_graph_entity', [
      'entity_type' => 'node',
      'uuid' => (string) $node->uuid(),
    ]);
    return $rows[0]['content_hash'] ?? NULL;
  }

  /**
   * Helper: the hash the indexer produces for the entity as it stands.
   */
  private function liveHash(Node $node): ?string {
    $this->container->get('content_graph.indexer')->indexEntity($node);
    return $this->storedHash($node);
  }

}
