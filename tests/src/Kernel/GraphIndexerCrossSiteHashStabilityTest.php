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
 * Tests that content_hash is comparable between two separate sites.
 *
 * The hash answers "does the target hold the same content as the
 * package", so it may only cover values two sites holding identical
 * content would agree on. Serial IDs, revision IDs, `changed`, and
 * revision metadata all come from per-site state.
 *
 * Before the hashableFields() narrowing on DefaultEntityProvider, those
 * were hashed. Applying an import bumped the target's revision ID and
 * `changed`, and wrote a revision log message, so the target's hash
 * diverged from the source's the moment the import landed. The planner
 * then compared the source-recorded imported_hash against the target's
 * recomputed content_hash, saw a difference, and classified the entity
 * as `conflict`. Conflict is a blocking status, so the entire next
 * apply aborted with nothing written, on content nobody had edited.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphIndexerCrossSiteHashStabilityTest extends KernelTestBase {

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
   * A new revision with unchanged content must not move the hash.
   *
   * This is what an import does to the target: it cuts a revision,
   * stamps a revision log message, and bumps `changed`, all without
   * changing a single packaged field value.
   */
  public function testImportStyleRevisionDoesNotMoveHash(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'cross site node',
      'status' => 1,
    ]);
    $node->save();

    $before = $this->indexAndReadHash($node);
    $this->assertNotEmpty($before);

    // Exactly what EntityApplier does on the receiving site.
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage('Imported by content_graph');
    $node->setRevisionCreationTime(time() + 3600);
    $node->setChangedTime(time() + 3600);
    $node->save();

    $this->assertSame(
      $before,
      $this->indexAndReadHash($node),
      'A revision that changes no packaged field value must not move the hash.',
    );
  }

  /**
   * Changing real content must still move the hash.
   *
   * The narrowing must not be so aggressive that genuine edits stop
   * being detected, otherwise the planner would skip work it should do.
   */
  public function testContentChangeStillMovesHash(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'before title',
      'status' => 1,
    ]);
    $node->save();

    $before = $this->indexAndReadHash($node);

    $node->setTitle('after title');
    $node->save();

    $this->assertNotSame(
      $before,
      $this->indexAndReadHash($node),
      'A real content edit must move the hash.',
    );
  }

  /**
   * Repointing a reference must move the hash.
   *
   * GraphNormalizer skips reference-like fields so the document does not
   * duplicate the edge table, and DefaultEntityProvider::normalize()
   * returns nothing to fill the gap. Change detection compares only the
   * hash, so without the reference fingerprint, retagging a node, swapping
   * its author, or adding, removing and reordering its paragraphs all left
   * the hash untouched and the planner reported skip_identical.
   */
  public function testChangingReferenceTargetMovesTheHash(): void {
    $first = User::create(['name' => 'first author', 'status' => 1]);
    $first->save();
    $second = User::create(['name' => 'second author', 'status' => 1]);
    $second->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'reference node',
      'status' => 1,
      'uid' => $first->id(),
    ]);
    $node->save();

    $before = $this->indexAndReadHash($node);

    $node->set('uid', $second->id());
    $node->save();

    $this->assertNotSame(
      $before,
      $this->indexAndReadHash($node),
      'Pointing a reference at a different entity must move the hash.',
    );
  }

  /**
   * The reference fingerprint must not reintroduce per-site identifiers.
   *
   * Edge rows also carry source_revision_id and target_id, both per-site
   * serials. Folding either into the hash would undo the cross-site
   * stability the rest of this class exists to protect, and a new revision
   * would move the hash again exactly as it did before.
   */
  public function testReferenceFingerprintStaysCrossSiteStable(): void {
    $author = User::create(['name' => 'stable author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'stable reference node',
      'status' => 1,
      'uid' => $author->id(),
    ]);
    $node->save();

    $before = $this->indexAndReadHash($node);

    // A new revision changes source_revision_id on every edge row while
    // the reference itself stays put.
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage('Imported by content_graph');
    $node->setChangedTime(time() + 3600);
    $node->save();

    $this->assertSame(
      $before,
      $this->indexAndReadHash($node),
      'Edge revision IDs must not reach the hash.',
    );
  }

  /**
   * The serial entity ID must not contribute to the hash.
   *
   * The normalizer emits `id` next to `fields`, and the provider allowlist
   * only narrows `fields`, so the per-site auto-increment reached the hash
   * even after the field-level leaks were closed. Any entity an import
   * created on the target holds a different serial there, so its hash could
   * never match the source's.
   */
  public function testSerialIdDoesNotContributeToTheHash(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'serial id node',
      'status' => 1,
    ]);
    $node->save();

    // The normalizer emits the serial next to the fields, and the provider
    // allowlist narrows only `fields`, which is why the indexer has to drop
    // it explicitly rather than relying on that filter.
    $normalized = $this->container->get('content_graph.normalizer')->normalize($node);
    $this->assertArrayHasKey('id', $normalized, 'The normalizer still emits the serial id.');

    $before = $this->indexAndReadHash($node);

    // Two sites holding identical content under different serials is the
    // real scenario, and it is guaranteed for anything an import created on
    // the target. Mutating the ID in memory is the only way to reproduce it
    // inside a single database. Not saved: the index row is keyed by UUID,
    // so reindexing overwrites the same row.
    $node->set('nid', (int) $node->id() + 1000);

    $this->assertSame(
      $before,
      $this->indexAndReadHash($node),
      'The per-site serial id must not affect the hash.',
    );
  }

  /**
   * Site-local keys must be absent from the hashable field list.
   */
  public function testSiteLocalKeysAreNotHashable(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'field list node',
      'status' => 1,
    ]);
    $node->save();

    $provider = $this->container->get('plugin.manager.content_graph_provider')
      ->getProviderForEntity($node);
    $this->assertNotNull($provider, 'A node must resolve to a provider.');
    $hashable = $provider->hashableFields($node);

    $this->assertIsArray($hashable, 'The default provider must return an allowlist, not NULL.');
    foreach (['nid', 'vid', 'changed', 'revision_timestamp', 'revision_log', 'revision_uid'] as $excluded) {
      $this->assertNotContains($excluded, $hashable, sprintf('%s is site-local and must not be hashed.', $excluded));
    }
    foreach (['title', 'status', 'uid'] as $included) {
      $this->assertContains($included, $hashable, sprintf('%s is real content and must be hashed.', $included));
    }
  }

  /**
   * Helper: index the node and return its stored content_hash.
   */
  private function indexAndReadHash(Node $node): ?string {
    $this->container->get('content_graph.indexer')->indexEntity($node);
    $rows = $this->container->get('content_graph.database')->rows('content_graph_entity', [
      'entity_type' => 'node',
      'uuid' => (string) $node->uuid(),
    ]);
    return $rows[0]['content_hash'] ?? NULL;
  }

}
