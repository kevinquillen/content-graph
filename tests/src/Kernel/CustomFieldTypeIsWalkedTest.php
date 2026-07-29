<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Verifies that custom reference field types are walked correctly.
 *
 * Field types declared by contrib or custom modules are resolved via
 * the FieldTypeClassifier's inheritance check. This is the regression
 * test against the "missed cohesion_entity_reference_revisions" class
 * of bug: any field type whose plugin class extends
 * EntityReferenceRevisionsItem (or any other recognized reference base)
 * should emit an edge AND get skipped from the normalized body.
 *
 * The test uses a synthetic field type plugin (`cgcf_test_err_ref`)
 * declared in the `content_graph_custom_field_test` fixture module.
 * The plugin extends EntityReferenceRevisionsItem with a distinct
 * plugin ID, mirroring the shape of Site Studio's
 * cohesion_entity_reference_revisions.
 *
 * Without the classifier fix this test would fail at the edge
 * assertion: the legacy hardcoded list would skip the custom type.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class CustomFieldTypeIsWalkedTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'entity_reference_revisions',
    'paragraphs',
    'file',
    'content_graph',
    'content_graph_custom_field_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('node_type');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('paragraphs_type');
    $this->installEntitySchema('file');
    $this->installConfig(['filter', 'node']);

    NodeType::create(['type' => 'host', 'name' => 'Host'])->save();
    ParagraphsType::create(['id' => 'content', 'label' => 'Content'])->save();

    // Attach the custom-typed field to the node type. The field type's
    // plugin class extends EntityReferenceRevisionsItem — so the
    // classifier should resolve it to 'entity_reference_revisions'.
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_custom_layout',
      'type' => 'cgcf_test_err_ref',
      'settings' => ['target_type' => 'paragraph'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'host',
      'field_name' => 'field_custom_layout',
      'label' => 'Custom layout',
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => ['target_bundles' => ['content' => 'content']],
      ],
    ])->save();
  }

  /**
   * Emits an edge for a custom reference field type.
   */
  public function testEdgeIsEmittedForCustomReferenceField(): void {
    // Create a paragraph (the reference target) and a host node
    // referencing it via the custom field type.
    $paragraph = Paragraph::create([
      'type' => 'content',
    ]);
    $paragraph->save();

    $node = Node::create([
      'type' => 'host',
      'title' => 'Has custom layout',
      'field_custom_layout' => [
        ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()],
      ],
    ]);
    $node->save();

    // Trigger indexing.
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($node);

    // Assert: an edge exists from the node to the paragraph.
    $rows = $this->container->get('database')
      ->select('content_graph_edge', 'e')
      ->fields('e')
      ->condition('source_entity_type', 'node')
      ->condition('source_uuid', $node->uuid())
      ->execute()
      ->fetchAll(FetchAs::Associative);

    $matches = array_filter($rows, static fn (array $r): bool =>
      $r['field_name'] === 'field_custom_layout'
      && $r['target_entity_type'] === 'paragraph'
      && $r['target_uuid'] === $paragraph->uuid()
    );
    $this->assertCount(
      1,
      $matches,
      'Custom field type extending EntityReferenceRevisionsItem must emit an edge — this is the regression test for cohesion_entity_reference_revisions and similar.',
    );
  }

  /**
   * Skips a custom reference field from the normalized body.
   */
  public function testNormalizerSkipsCustomReferenceFieldFromBody(): void {
    $paragraph = Paragraph::create(['type' => 'content']);
    $paragraph->save();
    $node = Node::create([
      'type' => 'host',
      'title' => 'Has custom layout',
      'field_custom_layout' => [
        ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()],
      ],
    ]);
    $node->save();

    $payload = $this->container->get('content_graph.normalizer')->normalize($node);

    // The custom reference field is reference-like, so it must NOT be
    // serialized into the document body — its data lives in the edges
    // table.
    $this->assertArrayNotHasKey(
      'field_custom_layout',
      $payload['fields'] ?? [],
      'Reference-shaped custom fields must be excluded from the normalized body to avoid duplicating edge data.',
    );
  }

}
