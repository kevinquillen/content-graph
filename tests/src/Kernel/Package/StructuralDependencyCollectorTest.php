<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\StructuralDependencyCollectorInterface;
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
 * Tests the structural dependency collector that powers the requires block.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class StructuralDependencyCollectorTest extends KernelTestBase {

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
   * The structural dependency collector under test.
   */
  private StructuralDependencyCollectorInterface $collector;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    $this->collector = $this->container->get(StructuralDependencyCollectorInterface::class);
  }

  /**
   * The block must list every entity type, bundle, and field touched.
   */
  public function testCollectsEntityTypesBundlesAndFields(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createEntityReferenceField('node', 'article', 'field_tags', 'taxonomy_term');

    $author = User::create(['name' => 'collector author', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'collector tag']);
    $term->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'collector node',
      'uid' => $author->id(),
      'status' => 1,
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    $requires = $this->collector->collect([$node, $term, $author]);

    // Modules: node, taxonomy, user are the providers of the entity types in
    // the closure; field/text/user provide the field types in use.
    $this->assertContains('node', $requires['modules']);
    $this->assertContains('taxonomy', $requires['modules']);
    $this->assertContains('user', $requires['modules']);

    // The closure spans three (entity_type, bundle) tuples.
    $bundle_keys = array_map(static fn (array $b): string => $b['entity_type'] . ':' . $b['bundle'], $requires['bundles']);
    $this->assertContains('node:article', $bundle_keys);
    $this->assertContains('taxonomy_term:tags', $bundle_keys);
    $this->assertContains('user:user', $bundle_keys);

    // field_tags is the field we explicitly created; its type must be
    // captured so the importer can detect drift.
    $field_tags = array_values(array_filter(
      $requires['fields'],
      static fn (array $f): bool => $f['entity_type'] === 'node' && $f['field'] === 'field_tags',
    ));
    $this->assertNotEmpty($field_tags, 'field_tags must appear in the requires block.');
    $this->assertSame('entity_reference', $field_tags[0]['type']);
    $this->assertSame('article', $field_tags[0]['bundle']);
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
