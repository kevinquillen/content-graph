<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * End-to-end test: closure -> serialize -> assets -> manifest -> zip.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ContentPackageBuilderTest extends KernelTestBase {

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
   * A package built from a node root must contain manifest, graph, and entities.
   */
  public function testBuildsArchiveFromNodeRoot(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createEntityReferenceField('node', 'article', 'field_tags', 'taxonomy_term');

    $author = User::create([
      'name' => 'pkg author',
      'mail' => 'pkg@example.test',
      'pass' => 'never-leaked',
      'status' => 1,
    ]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'pkg tag']);
    $term->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'pkg node',
      'uid' => $author->id(),
      'status' => 1,
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    // Live-index the dependency closure so the graph tables are populated.
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $output = tempnam(sys_get_temp_dir(), 'cg-pkg-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $report = $builder->build(
        roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
        outputPath: $output,
      );

      $this->assertNotEmpty($report['package_uuid']);
      $this->assertSame($output, $report['output_path']);
      $this->assertGreaterThan(0, $report['counts']['entities']);
      $this->assertFileExists($output);

      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($output) === TRUE);

      $manifest = json_decode($zip->getFromName('manifest.json'), TRUE);
      $this->assertSame($report['package_uuid'], $manifest['package_uuid']);
      $this->assertSame($report['counts']['entities'], $manifest['counts']['entities']);
      $this->assertContains('node', $manifest['requires']['modules']);

      $nodePayload = json_decode($zip->getFromName('entities/node/' . $node->uuid() . '.json'), TRUE);
      $this->assertSame($node->uuid(), $nodePayload['uuid']);
      $this->assertSame('article', $nodePayload['bundle']);

      $userPayload = json_decode($zip->getFromName('entities/user/' . $author->uuid() . '.json'), TRUE);
      $this->assertNotNull($userPayload, 'User in the closure must be packaged.');
      $this->assertTrue($userPayload['user_stub'], 'User payload must be marked as a stub.');
      $this->assertArrayNotHasKey('pass', $userPayload['fields'], 'Password must never appear in the package.');

      // Verify the closure pulled the taxonomy term in too.
      $termPath = 'entities/taxonomy_term/' . $term->uuid() . '.json';
      $this->assertNotFalse($zip->getFromName($termPath), 'Referenced term must be packaged.');

      // checksums.json must list manifest + graph + every entity payload.
      $checksums = json_decode($zip->getFromName('checksums.json'), TRUE);
      $this->assertArrayHasKey('manifest.json', $checksums['files']);
      $this->assertArrayHasKey('graph.json', $checksums['files']);
      $this->assertArrayHasKey($termPath, $checksums['files']);
      $zip->close();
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

}
