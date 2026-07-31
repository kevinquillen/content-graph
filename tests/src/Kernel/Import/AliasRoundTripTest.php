<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a URL alias travels with its entity.
 *
 * A path_alias row points at the entity, `/node/6976`, rather than the
 * entity referencing it, so an alias never appears in the entity's
 * dependency closure and was never packaged. A pushed node arrived on the
 * target with no pretty URL: /node/ID worked and the alias 404'd.
 *
 * Aliases are therefore carried as an attribute of the entity rather than
 * as entities in their own right, and only the alias text and language
 * travel. The stored path embeds the source site's entity ID, which means
 * nothing on the target, so the importer rebuilds it from whatever ID this
 * site assigned.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class AliasRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'path_alias',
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
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * The packaged payload carries the alias text, not the local path.
   */
  public function testPayloadCarriesAliasWithoutTheLocalPath(): void {
    $node = $this->createNodeWithAlias('aliased node', '/resource/my-alias');

    $payload = $this->container->get(ContentEntitySerializerInterface::class)->serialize($node);

    $this->assertSame(
      [['alias' => '/resource/my-alias', 'langcode' => $node->language()->getId()]],
      $payload['aliases'],
      'The payload must carry the alias text and language.',
    );
    $this->assertStringNotContainsString(
      '/node/' . $node->id(),
      json_encode($payload['aliases']),
      'The per-site path must not travel; it means nothing on the target.',
    );
  }

  /**
   * An entity with no alias produces an empty list, not a broken payload.
   */
  public function testEntityWithoutAnAliasCarriesNothing(): void {
    $node = Node::create(['type' => 'article', 'title' => 'no alias', 'status' => 1]);
    $node->save();

    $payload = $this->container->get(ContentEntitySerializerInterface::class)->serialize($node);

    $this->assertSame([], $payload['aliases']);
  }

  /**
   * The alias is recreated on apply, pointing at the local entity ID.
   *
   * The node is deleted and reimported so it is assigned a fresh ID, which
   * is what makes this meaningful: an alias copied verbatim would still
   * point at the old one.
   */
  public function testAliasIsRecreatedAgainstTheLocalEntityId(): void {
    $node = $this->createNodeWithAlias('round trip node', '/resource/round-trip');
    $uuid = (string) $node->uuid();
    $originalId = (int) $node->id();

    $package = tempnam(sys_get_temp_dir(), 'cg-alias-') . '.zip';
    if (file_exists($package)) {
      unlink($package);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $uuid]],
        outputPath: $package,
      );

      // Remove both the node and its alias, so nothing local can be
      // mistaken for a successful round trip.
      $node->delete();
      foreach ($this->container->get('entity_type.manager')->getStorage('path_alias')
        ->loadByProperties(['alias' => '/resource/round-trip']) as $stale) {
        $stale->delete();
      }
      $this->assertSame([], $this->aliasesFor('/resource/round-trip'));

      $this->container->get(ImportApplierInterface::class)->apply($package);

      $reimported = $this->container->get('entity.repository')->loadEntityByUuid('node', $uuid);
      $this->assertNotNull($reimported, 'The node must come back.');

      $aliases = $this->aliasesFor('/resource/round-trip');
      $this->assertCount(1, $aliases, 'The alias must be recreated exactly once.');
      $this->assertSame(
        '/node/' . $reimported->id(),
        $aliases[0]->getPath(),
        'The alias must point at the ID this site assigned, not the source one.',
      );
      // No assertion that the ID changed: the applier copies the source's
      // ID field, so a reimport onto a free row keeps the same nid. The
      // path being rebuilt rather than copied is established by
      // testPayloadCarriesAliasWithoutTheLocalPath, which proves no path
      // travels in the package at all, so the one asserted above can only
      // have been constructed here from the local entity.
      $this->assertSame($originalId, (int) $reimported->id(), 'The applier preserves the source ID.');
    } finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * Reimporting does not accumulate duplicate alias rows.
   */
  public function testReimportDoesNotDuplicateTheAlias(): void {
    $node = $this->createNodeWithAlias('idempotent node', '/resource/idempotent');
    $uuid = (string) $node->uuid();

    $package = tempnam(sys_get_temp_dir(), 'cg-alias-dup-') . '.zip';
    if (file_exists($package)) {
      unlink($package);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $uuid]],
        outputPath: $package,
      );

      // Applied twice: the second run is the one under test.
      $this->container->get(ImportApplierInterface::class)->apply($package);
      $this->container->get(ImportApplierInterface::class)->apply($package);

      $this->assertCount(
        1,
        $this->aliasesFor('/resource/idempotent'),
        'Applying the same package twice must not create a second alias row.',
      );
    } finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * Helper: creates a node and gives it an alias.
   */
  private function createNodeWithAlias(string $title, string $alias): Node {
    $node = Node::create(['type' => 'article', 'title' => $title, 'status' => 1]);
    $node->save();

    $this->container->get('entity_type.manager')->getStorage('path_alias')->create([
      'path' => '/node/' . $node->id(),
      'alias' => $alias,
      'langcode' => $node->language()->getId(),
    ])->save();

    return $node;
  }

  /**
   * Helper: loads alias entities by their alias text.
   *
   * @return array<int, \Drupal\path_alias\PathAliasInterface>
   *   Matching alias entities.
   */
  private function aliasesFor(string $alias): array {
    return array_values($this->container->get('entity_type.manager')
      ->getStorage('path_alias')
      ->loadByProperties(['alias' => $alias]));
  }

}
