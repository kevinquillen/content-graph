<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the live indexer that runs on every preview request.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ContentGraphLiveIndexerTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'file',
    'filter',
    'image',
    'media',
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
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    $this->installConfig(['field', 'file', 'filter', 'image', 'media', 'node', 'system']);
  }

  /**
   * The live indexer must walk references and index every supported target.
   */
  public function testLiveIndexerWalksReferencedEntities(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    $this->createReferenceField('node', 'article', 'field_media', 'media');
    $this->createReferenceField('node', 'article', 'field_tags', 'taxonomy_term');

    $author = User::create(['name' => 'live author', 'status' => 1]);
    $author->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'live tag']);
    $term->setNewRevision(FALSE);
    $term->save();
    $file = File::create([
      'uri' => 'public://live-indexer.txt',
      'filename' => 'live-indexer.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => 'live media',
      'field_media_image' => ['target_id' => $file->id()],
    ]);
    $media->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'live node',
      'uid' => $author->id(),
      'status' => 1,
      'field_media' => ['target_id' => $media->id()],
      'field_tags' => ['target_id' => $term->id()],
    ]);
    $node->save();

    // Saves index inline now, so each entity above already has a row of
    // its own. Clear the projection so what follows measures the closure
    // walk rather than the side effect of having saved each entity: the
    // point of this test is that indexing the node reaches everything
    // reachable from it, not that saving a media item indexes that media
    // item.
    $this->container->get('database')->truncate('content_graph_entity')->execute();
    $this->assertGraphRowCount('node', 0);
    $this->assertGraphRowCount('user', 0);
    $this->assertGraphRowCount('file', 0);

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    // All reachable supported entity types must now be in the projection.
    $this->assertGraphRowCount('node', 1);
    $this->assertGraphRowCount('media', 1);
    $this->assertGraphRowCount('file', 1);
    $this->assertGraphRowCount('taxonomy_term', 1);
    $this->assertGraphRowCount('user', 1);

    // The closure traversal should report zero missing dependencies.
    $closure = $this->container->get('content_graph.traversal')
      ->dependencyClosure([['entity_type' => 'node', 'uuid' => $node->uuid()]]);
    $this->assertSame([], $closure['missing']);
  }

  /**
   * Helper: assert the number of content_graph_entity rows for a type.
   */
  private function assertGraphRowCount(string $entity_type, int $expected): void {
    $count = (int) $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', $entity_type)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame($expected, $count, "Expected {$expected} {$entity_type} rows, found {$count}.");
  }

  /**
   * Helper: create an entity_reference field on a bundle.
   */
  private function createReferenceField(string $entity_type, string $bundle, string $field_name, string $target_type): void {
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
