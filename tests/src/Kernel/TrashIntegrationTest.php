<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph\TrashBridge;
use Drupal\trash\Trash;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests promotion against soft-deleted entities.
 *
 * Trash turns deletion from an event into state: it adds a `deleted`
 * timestamp base field and leaves the entity in place. That is what makes
 * deletion promotable at all, because the entity still exists to be
 * packaged, and the timestamp travels as an ordinary field value. No
 * tombstone format, no deletion manifest, no destructive apply path.
 *
 * The catch is that Trash's storage handler adds `WHERE deleted IS NULL`
 * to every query, so a trashed entity is invisible to loadByProperties().
 * That is correct for a site and wrong for the matcher, which asks "does
 * the target already have this uuid" and would answer "no" for something
 * that is merely trashed, making the planner plan a Create that then
 * collides with the ID the trashed row still holds.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class TrashIntegrationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_trash_test',
    'field',
    'filter',
    'node',
    'path_alias',
    'system',
    'text',
    'trash',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system', 'trash']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    // Opt nodes into the trash bin. Trash's own config subscriber
    // installs the `deleted` base field and swaps in the generated
    // storage handler in response to this save, so nothing here applies
    // schema updates by hand.
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();

    // Trash registers its per-entity-type handlers from a compiler pass
    // that reads trash.settings while the container is being built, so
    // enabling an entity type at runtime leaves the type with no handler
    // until the container is rebuilt. A real site rebuilds on the config
    // save; a kernel test has to ask.
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
  }

  /**
   * A trashed entity still counts as present on the target.
   *
   * The load that decides this is hidden from Trash by default, so
   * without the trash-aware loader the matcher reports the target does
   * not have the entity and the planner plans a Create against an ID that
   * is still occupied.
   */
  public function testMatcherResolvesTrashedEntity(): void {
    $node = $this->createAndTrash('matcher target');
    $uuid = (string) $node->uuid();

    $this->assertSame(
      [],
      $this->container->get('entity_type.manager')->getStorage('node')
        ->loadByProperties(['uuid' => $uuid]),
      'Precondition: an ordinary load must not see the trashed entity.',
    );

    $matched = $this->container->get(EntityMatcherInterface::class)->match('node', $uuid);
    $this->assertNotNull($matched, 'The matcher must still find it.');
    $this->assertSame($uuid, (string) $matched->uuid());
  }

  /**
   * The deleted timestamp travels in the package.
   *
   * This is the whole feature. Deletion promotes as a field value on an
   * entity that still exists, so the ordinary create/update path carries
   * it and nothing has to package or apply a deletion as such.
   */
  public function testDeletedTimestampIsSerialized(): void {
    $node = $this->createAndTrash('serialized target');
    $reloaded = $this->container->get(TrashAwareLoader::class)
      ->loadByUuid('node', (string) $node->uuid());

    $payload = $this->container->get(ContentEntitySerializerInterface::class)->serialize($reloaded);

    $this->assertArrayHasKey('deleted', $payload['fields'], 'The trash state must be packaged.');
    $this->assertNotEmpty(
      $payload['fields']['deleted']['values'][0]['value'] ?? NULL,
      'And it must carry the timestamp, not an empty marker.',
    );
  }

  /**
   * A live entity is unaffected.
   *
   * Guards against the loader or the serializer treating everything as
   * trashed, which would make the assertions above pass for the wrong
   * reason.
   */
  public function testLiveEntityIsUntouched(): void {
    $node = Node::create(['type' => 'article', 'title' => 'still here', 'status' => 1]);
    $node->save();

    $payload = $this->container->get(ContentEntitySerializerInterface::class)->serialize($node);
    $deleted = $payload['fields']['deleted']['values'][0]['value'] ?? NULL;

    $this->assertNotNull(
      $this->container->get(EntityMatcherInterface::class)->match('node', (string) $node->uuid()),
    );
    $this->assertEmpty($deleted, 'A live entity must carry no deletion timestamp.');
  }

  /**
   * The whole point: trashing on the source trashes it on the target.
   *
   * The pieces are verified separately above, but separately is not the
   * claim. This asserts the round trip: package an entity that is in the
   * trash, apply that package onto a site where the same entity is live,
   * and the target ends up trashed rather than untouched or destroyed.
   *
   * One site stands in for two. The entity is trashed, packaged, then
   * restored, which puts the target into the state a real target would be
   * in: same uuid, same ID, live. Applying then has to put it back in the
   * trash using only what the package carries.
   */
  public function testTrashStateSurvivesPackageRoundTrip(): void {
    $node = $this->createAndTrash('round trip target');
    $uuid = (string) $node->uuid();
    $loader = $this->container->get(TrashAwareLoader::class);

    $package = $this->buildPackage($uuid);

    try {
      // Put the target back to "live", which is what a real target looks
      // like before the deletion is promoted to it.
      Trash::restoreEntity($loader->loadByUuid('node', $uuid));
      $this->assertFalse(
        Trash::entityIsDeleted($loader->loadByUuid('node', $uuid)),
        'Precondition: the target must start live.',
      );

      $report = $this->container->get(ImportApplierInterface::class)->apply($package);
      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $after = $loader->loadByUuid('node', $uuid);
      $this->assertNotNull($after, 'The entity must still exist: this is soft deletion.');
      $this->assertTrue(
        Trash::entityIsDeleted($after),
        'Applying a package built from a trashed entity must trash the target.',
      );
    }
    finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * The other direction: restoring on the source restores on the target.
   *
   * This is the case the serializer cannot express. Restoring clears the
   * timestamp, and a field that serializes to nothing is omitted from the
   * package entirely, so a restored entity travels with no `deleted` key
   * at all. The applier writes only the fields the payload contains, which
   * is what stops an import blanking everything the package does not
   * mention, so nothing would ever clear the target's timestamp and a
   * trashed target would stay trashed while the source showed it live.
   *
   * One site stands in for two again, in the opposite arrangement: the
   * entity is restored, packaged live, then trashed to put the target into
   * the state a real target would be in.
   */
  public function testRestoreSurvivesPackageRoundTrip(): void {
    $node = $this->createAndTrash('restore round trip target');
    $uuid = (string) $node->uuid();
    $loader = $this->container->get(TrashAwareLoader::class);

    Trash::restoreEntity($loader->loadByUuid('node', $uuid));

    $package = $this->buildPackage($uuid);
    try {
      $this->assertArrayNotHasKey(
        'deleted',
        $this->container->get(ContentEntitySerializerInterface::class)
          ->serialize($loader->loadByUuid('node', $uuid))['fields'],
        'Precondition: a restored entity packages with no deletion timestamp at all.',
      );

      // Put the target back in the trash, which is what a real target
      // looks like before the restore is promoted to it.
      $loader->loadByUuid('node', $uuid)->delete();
      $this->assertTrue(
        Trash::entityIsDeleted($loader->loadByUuid('node', $uuid)),
        'Precondition: the target must start trashed.',
      );

      $report = $this->container->get(ImportApplierInterface::class)->apply($package);
      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $after = $loader->loadByUuid('node', $uuid);
      $this->assertNotNull($after);
      $this->assertFalse(
        Trash::entityIsDeleted($after),
        'Applying a package built from a restored entity must restore the target.',
      );
    }
    finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * Promoting a trash fires the hooks a local trash fires.
   *
   * Writing `deleted` trashes the row and nothing else. Locally, Trash
   * brackets the same write with its handler and its storage hooks, which
   * is where the rest of the behaviour lives: the default handler skips
   * Pathauto and removes the path aliases and menu links core would have
   * removed on a hard delete. A promoted deletion that skips them leaves
   * the target observably different from a locally deleted one.
   *
   * The hooks are asserted rather than any one integration's response to
   * them, because those have their own preconditions — Trash only touches
   * aliases when `path_alias` is itself trash-enabled, for instance — and
   * what content_graph owns is the invocation, not the reaction.
   */
  public function testPromotedTrashFiresTrashHooks(): void {
    $node = $this->createAndTrash('hook target');
    $uuid = (string) $node->uuid();
    $loader = $this->container->get(TrashAwareLoader::class);

    $package = $this->buildPackage($uuid);
    try {
      Trash::restoreEntity($loader->loadByUuid('node', $uuid));
      $this->container->get('state')->delete('content_graph_trash_test.hooks');

      $report = $this->container->get(ImportApplierInterface::class)->apply($package);
      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $this->assertSame(
        [
          'node_pre_trash_delete:' . $uuid,
          'entity_pre_trash_delete:' . $uuid,
          'node_trash_delete:' . $uuid,
          'entity_trash_delete:' . $uuid,
        ],
        $this->recordedHooks(),
        'A promoted trash must fire the same hooks, in the same order, as a local one.',
      );
    }
    finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * Promoting a restore hands the restore to Trash rather than faking it.
   *
   * Clearing the timestamp by hand would leave the target live and
   * everything hanging off a restore undone. Delegating means Trash writes
   * its own revision and runs its own pre and post restore handlers, so
   * the aliases it removed on the way in come back on the way out.
   */
  public function testPromotedRestoreFiresTrashHooks(): void {
    $node = $this->createAndTrash('restore hook target');
    $uuid = (string) $node->uuid();
    $loader = $this->container->get(TrashAwareLoader::class);

    Trash::restoreEntity($loader->loadByUuid('node', $uuid));
    $package = $this->buildPackage($uuid);
    try {
      $loader->loadByUuid('node', $uuid)->delete();
      $this->container->get('state')->delete('content_graph_trash_test.hooks');

      $report = $this->container->get(ImportApplierInterface::class)->apply($package);
      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $this->assertSame(
        [
          'entity_pre_trash_restore:' . $uuid,
          'entity_trash_restore:' . $uuid,
        ],
        $this->recordedHooks(),
        'A promoted restore must go through Trash, which fires its restore hooks.',
      );
    }
    finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * A live-to-live update touches no trash hook at all.
   *
   * The reconciliation reads an absent timestamp as a restore, so this
   * guards the case where absent means nothing happened: an ordinary
   * update to an entity that was never trashed must not look like one.
   */
  public function testOrdinaryUpdateFiresNoTrashHooks(): void {
    $node = Node::create(['type' => 'article', 'title' => 'untouched', 'status' => 1]);
    $node->save();
    $uuid = (string) $node->uuid();

    $package = $this->buildPackage($uuid);
    try {
      $this->container->get('state')->delete('content_graph_trash_test.hooks');

      $report = $this->container->get(ImportApplierInterface::class)->apply($package);
      $this->assertTrue($report->completed, $report->abortReason ?? 'apply should complete');

      $this->assertSame([], $this->recordedHooks());
      $this->assertFalse(
        Trash::entityIsDeleted($this->container->get(TrashAwareLoader::class)->loadByUuid('node', $uuid)),
      );
    }
    finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * Trash still stores its state where content_graph reads it.
   *
   * Trash marks `deleted` internal, meaning not part of its public API,
   * and content_graph reads and writes it anyway because it is the actual
   * state and no public accessor preserves the source site's timestamp.
   * That is a deliberate bet on an internal detail, so it gets a test that
   * fails loudly rather than a feature that stops working quietly: if a
   * Trash release renames the field, moves it off the entity, or hands it
   * to another provider, this breaks before the round trips do.
   */
  public function testTrashStillStoresStateInTheDeletedField(): void {
    $definition = Node::create(['type' => 'article', 'title' => 'field guard'])
      ->getFieldDefinition(TrashBridge::DELETED_FIELD);

    $this->assertNotNull(
      $definition,
      'Trash no longer adds a "deleted" field to the entity types it manages.',
    );
    $this->assertSame(
      'trash',
      $definition->getFieldStorageDefinition()->getProvider(),
      'The "deleted" field is no longer provided by Trash.',
    );
    $this->assertTrue(
      $definition->isInternal(),
      'Trash no longer marks "deleted" internal, so its public API may now cover this.',
    );
  }

  /**
   * Trash's entity-type field does not opt every bundle into deletion.
   */
  public function testTrashManagementRespectsBundleConfiguration(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->config('trash.settings')
      ->set('enabled_entity_types', ['node' => ['article']])
      ->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();

    $article = Node::create(['type' => 'article', 'title' => 'managed']);
    $page = Node::create(['type' => 'page', 'title' => 'not managed']);
    $trash = $this->container->get(TrashBridge::class);

    $this->assertTrue($trash->managesDeletion($article));
    $this->assertFalse(
      $trash->managesDeletion($page),
      'The base field exists for the whole entity type, but an excluded bundle is not Trash-managed.',
    );

    $result = $this->container->get(\Drupal\content_graph\Import\StructuralPreflightInterface::class)->check([
      'modules' => [],
      'bundles' => [],
      'fields' => [[
        'entity_type' => 'node',
        'bundle' => 'page',
        'field' => 'deleted',
        'type' => 'timestamp',
      ]],
    ]);
    $this->assertFalse($result['passed']);
    $this->assertSame('trash_bundle_not_enabled', $result['findings'][0]['code']);
  }

  /**
   * Helper: creates a node and puts it in the trash.
   */
  private function createAndTrash(string $title): Node {
    $node = Node::create(['type' => 'article', 'title' => $title, 'status' => 1]);
    $node->save();
    // With Trash active this soft-deletes rather than removing the row.
    $node->delete();
    return $node;
  }

  /**
   * The projection knows a trashed entity is trashed.
   *
   * Without Trash this is free: delete() fires hook_entity_delete, the
   * indexer tombstones the row, and the traversal filters it out. With
   * Trash the same delete() is a save, so it arrives as hook_entity_update
   * and the indexer refreshes the row as live. The graph then reports
   * trashed content as present, which is what every downstream consumer of
   * the projection reads.
   *
   * The state lands in `trashed`, not `deleted`. They answer different
   * questions: `deleted` is a tombstone and is what the traversal and the
   * packager filter on, so writing it here would make trashed content
   * unpackageable — and promoting it is the entire feature.
   */
  public function testProjectionRecordsTrashState(): void {
    $node = $this->createAndTrash('projection target');

    $this->assertSame(
      ['trashed' => '1', 'deleted' => '0'],
      $this->projectionState((string) $node->uuid()),
      'A trashed entity is in the bin, not a tombstone.',
    );
  }

  /**
   * Restoring puts the projection row back.
   *
   * The reverse of the above, and the reason the indexer cannot simply
   * flag and forget: a restore is another ordinary save, and the row has
   * to come back to life with it.
   */
  public function testProjectionRecordsRestore(): void {
    $node = $this->createAndTrash('projection restore target');
    $uuid = (string) $node->uuid();
    Trash::restoreEntity($this->container->get(TrashAwareLoader::class)->loadByUuid('node', $uuid));

    $this->assertSame(
      ['trashed' => '0', 'deleted' => '0'],
      $this->projectionState($uuid),
      'A restored entity must be live in the projection again.',
    );
  }

  /**
   * A trashed entity stays reachable, because it stays promotable.
   *
   * The guard on the choice of column. If the trash state had gone into
   * `deleted`, the traversal would filter the entity out and there would
   * be nothing left to package — which is the deletion this whole feature
   * exists to promote.
   */
  public function testTrashedEntityIsStillReachable(): void {
    $node = $this->createAndTrash('reachable target');
    $uuid = (string) $node->uuid();

    $closure = $this->container->get('content_graph.traversal')
      ->dependencyClosure([['entity_type' => 'node', 'uuid' => $uuid]]);

    $entity = NULL;
    foreach ($closure['entities'] ?? [] as $candidate) {
      if (($candidate['uuid'] ?? NULL) === $uuid) {
        $entity = $candidate;
        break;
      }
    }

    $this->assertNotNull($entity, 'A trashed entity must still be traversable.');
    $this->assertSame(1, $entity['trashed'], 'And the closure must say it is in the bin.');
    $this->assertSame(0, $entity['deleted']);
  }

  /**
   * Helper: the projection's two deletion flags for one node.
   *
   * @return array{trashed: string, deleted: string}
   *   The stored values, as strings so a missing row is visibly different
   *   from a zero.
   */
  private function projectionState(string $uuid): array {
    $row = $this->container->get('database')->select('content_graph_entity', 'e')
      ->fields('e', ['trashed', 'deleted'])
      ->condition('e.entity_type', 'node')
      ->condition('e.uuid', $uuid)
      ->execute()
      ->fetchAssoc();

    return [
      'trashed' => (string) ($row['trashed'] ?? 'no row'),
      'deleted' => (string) ($row['deleted'] ?? 'no row'),
    ];
  }

  /**
   * Helper: the trash hooks recorded since the last reset.
   *
   * @return list<string>
   *   Each entry is "hook_name:uuid", in invocation order.
   */
  private function recordedHooks(): array {
    return $this->container->get('state')->get('content_graph_trash_test.hooks', []);
  }

  /**
   * Helper: packages one entity by uuid and returns the package path.
   */
  private function buildPackage(string $uuid): string {
    $package = tempnam(sys_get_temp_dir(), 'cg-trash-') . '.zip';
    if (file_exists($package)) {
      unlink($package);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => $uuid]],
      outputPath: $package,
    );
    return $package;
  }

}
