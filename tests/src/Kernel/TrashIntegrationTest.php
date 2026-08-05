<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\TrashAwareLoader;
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
    'field',
    'filter',
    'node',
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

    $package = tempnam(sys_get_temp_dir(), 'cg-trash-') . '.zip';
    if (file_exists($package)) {
      unlink($package);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $uuid]],
        outputPath: $package,
      );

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
   * Helper: creates a node and puts it in the trash.
   */
  private function createAndTrash(string $title): Node {
    $node = Node::create(['type' => 'article', 'title' => $title, 'status' => 1]);
    $node->save();
    // With Trash active this soft-deletes rather than removing the row.
    $node->delete();
    return $node;
  }

}
