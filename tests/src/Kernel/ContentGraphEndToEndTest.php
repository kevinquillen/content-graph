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

/**
 * Tests content graph indexing, traversal, and preview behavior.
 */
#[Group('content_graph')]
final class ContentGraphEndToEndTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_file',
    'content_graph_media',
    'content_graph_taxonomy',
    'content_graph_user',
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
   * Tests graph behavior from entity creation through export preview.
   */
  public function testContentGraphEndToEnd(): void {
    $this->setUpSchemas();
    $this->setUpBundlesAndFields();

    $account = User::create([
      'name' => 'graph author',
      'status' => 1,
    ]);
    $account->save();

    $term = Term::create([
      'vid' => 'tags',
      'name' => 'Blue',
    ]);
    $term->save();

    $file = File::create([
      'uri' => 'public://graph-image.txt',
      'filename' => 'graph-image.txt',
      'filemime' => 'text/plain',
      'uid' => $account->id(),
      'status' => 1,
    ]);
    $file->save();

    $media = Media::create([
      'bundle' => 'image',
      'name' => 'Graph image',
      'field_media_image' => [
        'target_id' => $file->id(),
      ],
    ]);
    $media->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Graph root',
      'uid' => $account->id(),
      'status' => 1,
      'field_media' => [
        'target_id' => $media->id(),
      ],
      'field_tags' => [
        'target_id' => $term->id(),
      ],
    ]);
    $node->save();
    $old_node_revision_id = (string) $node->getRevisionId();

    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($term);
    $indexer->indexEntity($file);
    $indexer->indexEntity($media);
    $indexer->indexEntity($node);

    $this->assertGraphEntity('taxonomy_term', $term->uuid());
    $this->assertGraphEntity('file', $file->uuid());
    $this->assertGraphEntity('media', $media->uuid());
    $this->assertGraphEntity('node', $node->uuid());
    $this->assertGraphEdge('node', $node->uuid(), 'media', $media->uuid(), 'field_media');
    $this->assertGraphEdge('node', $node->uuid(), 'taxonomy_term', $term->uuid(), 'field_tags');
    $this->assertGraphEdge('media', $media->uuid(), 'file', $file->uuid(), 'field_media_image');

    $closure = $this->container->get('content_graph.traversal')
      ->dependencyClosure([['entity_type' => 'node', 'uuid' => $node->uuid()]]);
    $entity_keys = array_map(
      static fn (array $row): string => $row['entity_type'] . ':' . $row['uuid'],
      $closure['entities']
    );
    $this->assertContains('node:' . $node->uuid(), $entity_keys);
    $this->assertContains('media:' . $media->uuid(), $entity_keys);
    $this->assertContains('file:' . $file->uuid(), $entity_keys);
    $this->assertContains('taxonomy_term:' . $term->uuid(), $entity_keys);

    $new_term = Term::create([
      'vid' => 'tags',
      'name' => 'Green',
    ]);
    $new_term->save();
    $indexer->indexEntity($new_term);
    $node->setNewRevision(TRUE);
    $node->set('field_tags', ['target_id' => $new_term->id()]);
    $node->save();
    $new_node_revision_id = (string) $node->getRevisionId();
    $indexer->indexKnownRevisions($node);
    $this->assertGraphEdge(
      'node',
      $node->uuid(),
      'taxonomy_term',
      $term->uuid(),
      'field_tags',
      $old_node_revision_id,
    );
    $this->assertGraphEdge(
      'node',
      $node->uuid(),
      'taxonomy_term',
      $new_term->uuid(),
      'field_tags',
      $new_node_revision_id,
    );

    $default_revision_closure = $this->container->get('content_graph.traversal')
      ->dependencyClosure([['entity_type' => 'node', 'uuid' => $node->uuid()]]);
    $default_revision_keys = array_map(
      static fn (array $row): string => $row['entity_type'] . ':' . $row['uuid'],
      $default_revision_closure['entities']
    );
    $this->assertContains('taxonomy_term:' . $new_term->uuid(), $default_revision_keys);
    $this->assertNotContains('taxonomy_term:' . $term->uuid(), $default_revision_keys);

    $old_revision_closure = $this->container->get('content_graph.traversal')
      ->dependencyClosure([[
        'entity_type' => 'node',
        'uuid' => $node->uuid(),
        'revision_id' => $old_node_revision_id,
      ],
      ]);
    $old_revision_keys = array_map(
      static fn (array $row): string => $row['entity_type'] . ':' . $row['uuid'],
      $old_revision_closure['entities']
    );
    $this->assertContains('taxonomy_term:' . $term->uuid(), $old_revision_keys);
    $this->assertNotContains('taxonomy_term:' . $new_term->uuid(), $old_revision_keys);

    $indexer->deleteEntity('media', $media->uuid());
    $missing = $this->container->get('content_graph.traversal')
      ->dependencyClosure([['entity_type' => 'node', 'uuid' => $node->uuid()]])['missing'];
    $this->assertNotEmpty($missing);

    $manager = $this->container->get('content_graph.manager');
    $roots = [['entity_type' => 'node', 'uuid' => $node->uuid()]];
    $this->assertSame($manager->exportPreview($roots), $manager->exportPreview($roots));
  }

  /**
   * Regression test: indexKnownRevisions() must index non-revisionable types.
   *
   * File and user entities implement RevisionableInterface via ContentEntityBase
   * and their storage implements RevisionableStorageInterface, yet their entity
   * type definitions declare revisionable: false. A prior bug took the revision
   * walking branch for these types, collected only NULL revision IDs, and
   * returned 0 without ever writing to content_graph_entity.
   */
  public function testIndexKnownRevisionsIndexesNonRevisionableEntityTypes(): void {
    $this->setUpSchemas();

    $account = User::create([
      'name' => 'non revisionable user',
      'status' => 1,
    ]);
    $account->save();

    $file = File::create([
      'uri' => 'public://non-revisionable.txt',
      'filename' => 'non-revisionable.txt',
      'filemime' => 'text/plain',
      'uid' => $account->id(),
      'status' => 1,
    ]);
    $file->save();

    $indexer = $this->container->get('content_graph.indexer');
    $this->assertSame(1, $indexer->indexKnownRevisions($account));
    $this->assertSame(1, $indexer->indexKnownRevisions($file));

    $this->assertGraphEntity('user', $account->uuid());
    $this->assertGraphEntity('file', $file->uuid());
  }

  /**
   * Installs entity and graph schemas.
   */
  private function setUpSchemas(): void {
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
   * Creates test bundles and reference fields.
   */
  private function setUpBundlesAndFields(): void {
    Vocabulary::create([
      'vid' => 'tags',
      'name' => 'Tags',
    ])->save();
    NodeType::create([
      'type' => 'article',
      'name' => 'Article',
    ])->save();
    $this->createMediaType('image', [
      'id' => 'image',
      'label' => 'Image',
    ]);

    $this->createReferenceField('node', 'article', 'field_media', 'media');
    $this->createReferenceField('node', 'article', 'field_tags', 'taxonomy_term');
  }

  /**
   * Creates an entity reference field.
   */
  private function createReferenceField(string $entity_type, string $bundle, string $field_name, string $target_type): void {
    FieldStorageConfig::create([
      'entity_type' => $entity_type,
      'field_name' => $field_name,
      'type' => 'entity_reference',
      'settings' => [
        'target_type' => $target_type,
      ],
    ])->save();
    FieldConfig::create([
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'field_name' => $field_name,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Asserts that a graph entity row exists.
   */
  private function assertGraphEntity(string $entity_type, string $uuid): void {
    $count = $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', $entity_type)
      ->condition('uuid', $uuid)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame('1', (string) $count);
  }

  /**
   * Asserts that a graph edge row exists.
   */
  private function assertGraphEdge(
    string $source_type,
    string $source_uuid,
    string $target_type,
    string $target_uuid,
    string $field_name,
    ?string $source_revision_id = NULL,
  ): void {
    $count = $this->edgeCount(
      $source_type,
      $source_uuid,
      $target_type,
      $target_uuid,
      $field_name,
      $source_revision_id,
    );
    $this->assertSame('1', (string) $count);
  }

  /**
   * Asserts that a graph edge row does not exist.
   */
  private function edgeCount(
    string $source_type,
    string $source_uuid,
    string $target_type,
    string $target_uuid,
    string $field_name,
    ?string $source_revision_id = NULL,
  ): int {
    $query = $this->container->get('database')->select('content_graph_edge', 'e')
      ->condition('source_entity_type', $source_type)
      ->condition('source_uuid', $source_uuid)
      ->condition('target_entity_type', $target_type)
      ->condition('target_uuid', $target_uuid)
      ->condition('field_name', $field_name);
    if ($source_revision_id !== NULL) {
      $query->condition('source_revision_id', $source_revision_id);
    }
    return (int) $query->countQuery()
      ->execute()
      ->fetchField();
  }

}
