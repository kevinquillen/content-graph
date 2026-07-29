<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests bulk export modes that bypass dependency closure traversal.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ContentPackageBuilderBulkTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'taxonomy',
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
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
  }

  /**
   * Packages every indexed entity in the graph projection with --all.
   */
  public function testBuildBulkAllExportsEveryIndexedEntity(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $author = User::create(['name' => 'bulk author', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'bulk tag']);
    $term->save();
    $node = Node::create(['type' => 'article', 'title' => 'bulk node', 'uid' => $author->id(), 'status' => 1]);
    $node->save();

    // Index the node closure (pulls node + user), then index the term
    // directly so all three appear in the graph projection.
    $liveIndexer = $this->container->get('content_graph.live_indexer');
    $liveIndexer->indexDependencyClosure($node);
    $liveIndexer->indexDependencyClosure($term);

    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $output = $this->tempZip();

    try {
      $report = $builder->buildBulk(outputPath: $output);

      $this->assertGreaterThanOrEqual(3, $report['counts']['entities'], 'Bulk export must include node, user, term.');
      $this->assertFileExists($output);

      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($output) === TRUE);
      $manifest = json_decode($zip->getFromName('manifest.json'), TRUE);
      $this->assertSame([], $manifest['roots'], 'Bulk packages have no operator-selected roots.');
      $graph = json_decode($zip->getFromName('graph.json'), TRUE);
      $this->assertSame('bulk', $graph['mode']);
      $zip->close();
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Treats typed entities as roots and walks closure via --entity-types.
   *
   * The typed-bulk mode is not a hard filter — it's a root selector. Every
   * entity of the listed types becomes a root, then the outgoing closure
   * is walked normally. Referenced entities of *other* types (here: the
   * node's author user) ride along so the resulting package is
   * self-contained and applies cleanly on a fresh target.
   */
  public function testBuildBulkEntityTypesWalksClosureAcrossTypes(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->createEntityReferenceField('node', 'article', 'field_tags', 'taxonomy_term');

    $author = User::create(['name' => 'typed bulk author', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'closure-pulled tag']);
    $term->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'typed bulk node',
      'uid' => $author->id(),
      'status' => 1,
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    // Also create a stray user with no node reference. The closure walk
    // must NOT pull it in — only entities reachable from typed roots.
    $stray = User::create(['name' => 'stray user', 'status' => 1]);
    $stray->save();

    $liveIndexer = $this->container->get('content_graph.live_indexer');
    $liveIndexer->indexDependencyClosure($node);
    $liveIndexer->indexDependencyClosure($stray);

    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $output = $this->tempZip();

    try {
      $builder->buildBulk(outputPath: $output, entityTypes: ['node']);

      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($output) === TRUE);

      $entityNames = [];
      for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (str_starts_with($name, 'entities/')) {
          $entityNames[] = $name;
        }
      }
      $zip->close();

      $nodeEntities = array_filter($entityNames, static fn (string $n) => str_starts_with($n, 'entities/node/'));
      $userEntities = array_filter($entityNames, static fn (string $n) => str_starts_with($n, 'entities/user/'));
      $termEntities = array_filter($entityNames, static fn (string $n) => str_starts_with($n, 'entities/taxonomy_term/'));

      $this->assertCount(1, $nodeEntities, 'Typed bulk export must include the node.');
      $this->assertCount(1, $userEntities, 'Closure walk must pull in the node\'s referenced author user.');
      $this->assertCount(1, $termEntities, 'Closure walk must pull in the node\'s referenced taxonomy term.');
      // The stray user is not referenced by any node, so it must NOT ride
      // along despite living on the projection.
      $strayUuid = (string) $stray->uuid();
      foreach ($userEntities as $userName) {
        $this->assertStringNotContainsString(
          $strayUuid,
          $userName,
          'Unreferenced users must not appear in typed-bulk closures.',
        );
      }
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Helper: create an entity_reference field on a bundle.
   */
  private function createEntityReferenceField(string $entity_type, string $bundle, string $field_name, string $target_type): void {
    FieldStorageConfig::create([
      'entity_type' => $entity_type,
      'field_name' => $field_name,
      'type' => 'entity_reference',
      'settings' => ['target_type' => $target_type],
    ])->save();
    FieldConfig::create([
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'field_name' => $field_name,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Returns a unique temporary path for a bulk package archive.
   */
  private function tempZip(): string {
    $path = tempnam(sys_get_temp_dir(), 'cg-bulk-') . '.zip';
    if (file_exists($path)) {
      unlink($path);
    }
    return $path;
  }

}
