<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\Import\ImportContext;
use Drupal\content_graph_staging\Trash\TrashChangeTracker;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\trash\Trash;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the outbox that carries deletions to a destination.
 *
 * Deleting content is not an edit, so nothing about it reaches a
 * destination through the normal "send this entity" path — by the time an
 * editor would select it, it is in the bin and out of the lists they
 * select from. The outbox is what makes a deletion dispatchable at all: it
 * records the transition when it happens, and the next dispatch to a given
 * destination carries whatever has accumulated for it.
 *
 * Per destination, because two destinations are independently behind. A
 * cursor advanced by a dispatch to staging must not skip the same change
 * for production.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class TrashChangeTrackerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'key',
    'trash',
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', [
      'content_graph_staging_dispatch',
      'content_graph_staging_trash_change',
      'content_graph_staging_trash_cursor',
    ]);
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'system', 'trash']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    // Trash registers its handlers from a compiler pass that reads
    // trash.settings at build time, so enabling a type at runtime needs a
    // rebuild before the storage will soft-delete at all.
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
  }

  /**
   * Trashing records the entity, and acknowledging clears it.
   */
  public function testTrashIsRecordedThenAcknowledged(): void {
    $node = $this->createAndTrash('outbox target');
    $tracker = $this->container->get(TrashChangeTracker::class);

    $pending = $tracker->pending('staging_a');
    $this->assertSame(
      [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]],
      $pending->roots,
    );
    $this->assertGreaterThan(0, $pending->upperBound);

    $tracker->acknowledge('staging_a', $pending->upperBound);
    $this->assertSame([], $tracker->pending('staging_a')->roots, 'Acknowledged changes stop being pending.');
  }

  /**
   * Restoring is dispatchable too, and travels as current state.
   *
   * The outbox stores no direction, so this is the assertion that a
   * restore is not lost: it has to show up as a pending root the same way
   * a deletion does, and the package that carries it says what the entity
   * now is.
   */
  public function testRestoreIsRecorded(): void {
    $node = $this->createAndTrash('restore outbox target');
    $tracker = $this->container->get(TrashChangeTracker::class);
    $tracker->acknowledge('staging_a', $tracker->pending('staging_a')->upperBound);

    Trash::restoreEntity($this->loadIgnoringTrash((string) $node->uuid()));

    $this->assertSame(
      [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]],
      $tracker->pending('staging_a')->roots,
      'A restore must be dispatchable, or the target stays trashed forever.',
    );
  }

  /**
   * Each destination has its own cursor.
   */
  public function testCursorsAreIndependentPerDestination(): void {
    $node = $this->createAndTrash('two destinations');
    $tracker = $this->container->get(TrashChangeTracker::class);

    $tracker->acknowledge('staging_a', $tracker->pending('staging_a')->upperBound);

    $this->assertSame([], $tracker->pending('staging_a')->roots);
    $this->assertSame(
      [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]],
      $tracker->pending('production')->roots,
      'A dispatch to one destination must not consume another\'s pending changes.',
    );
  }

  /**
   * Repeated transitions collapse to one root.
   *
   * What the destination needs is the entity's current state, not a replay
   * of how it got there.
   */
  public function testRepeatedTransitionsCollapseToOneRoot(): void {
    $node = $this->createAndTrash('churn target');
    $uuid = (string) $node->uuid();
    Trash::restoreEntity($this->loadIgnoringTrash($uuid));
    $this->loadIgnoringTrash($uuid)->delete();

    $pending = $this->container->get(TrashChangeTracker::class)->pending('staging_a');
    $this->assertSame([['entity_type' => 'node', 'uuid' => $uuid]], $pending->roots);
    $this->assertGreaterThan(1, $pending->eventCount, 'Sanity: several transitions were recorded.');
  }

  /**
   * A purged entity is consumed rather than retried forever.
   *
   * Emptying the trash hard-deletes, and hard deletion deliberately does
   * not promote. The row must not sit at the head of the queue failing to
   * resolve against something that will never come back.
   */
  public function testPurgedEntityIsDroppedAndTheCursorMovesOn(): void {
    $node = $this->createAndTrash('purge target');
    $tracker = $this->container->get(TrashChangeTracker::class);

    // Purge: a real delete, outside the trash context.
    $this->container->get('trash.manager')->executeInTrashContext(
      'ignore',
      fn () => $this->loadIgnoringTrash((string) $node->uuid())->delete(),
    );

    $pending = $tracker->pending('staging_a');
    $this->assertSame([], $pending->roots, 'A purged entity has nothing to promote.');
    $this->assertGreaterThan(0, $pending->upperBound, 'But the row is still consumed.');
  }

  /**
   * An imported deletion is not recorded as this site's own.
   *
   * Applying a package fires Trash's hooks on purpose, so integrations see
   * a promoted deletion the same way they see a local one. Recording it
   * here would make the target dispatch it straight back out, and between
   * two sites that each dispatch to the other it never stops.
   */
  public function testImportedTransitionsAreNotRecorded(): void {
    $tracker = $this->container->get(TrashChangeTracker::class);

    $this->container->get(ImportContext::class)->applying(function (): void {
      $this->createAndTrash('imported deletion');
    });

    $this->assertSame(
      [],
      $tracker->pending('staging_a')->roots,
      'A deletion that arrived in an import must not be queued for re-dispatch.',
    );
  }

  /**
   * The guard is scoped to the import, not left switched on.
   */
  public function testRecordingResumesAfterTheImportFinishes(): void {
    $context = $this->container->get(ImportContext::class);
    $context->applying(function (): void {
      $this->createAndTrash('during import');
    });

    $this->assertFalse($context->isApplying());
    $local = $this->createAndTrash('after import');

    $this->assertSame(
      [['entity_type' => 'node', 'uuid' => (string) $local->uuid()]],
      $this->container->get(TrashChangeTracker::class)->pending('staging_a')->roots,
    );
  }

  /**
   * Helper: creates a node and puts it in the trash.
   */
  private function createAndTrash(string $title): Node {
    $node = Node::create(['type' => 'page', 'title' => $title]);
    $node->save();
    $node->delete();
    return $node;
  }

  /**
   * Helper: loads a node by uuid, trashed ones included.
   */
  private function loadIgnoringTrash(string $uuid): Node {
    $entity = $this->container->get('content_graph.trash_aware_loader')->loadByUuid('node', $uuid);
    $this->assertInstanceOf(Node::class, $entity);
    return $entity;
  }

}
