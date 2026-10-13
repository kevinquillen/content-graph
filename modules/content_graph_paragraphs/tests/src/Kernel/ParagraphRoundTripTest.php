<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_paragraphs\Kernel;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Entity\EntityInterface;

/**
 * Round-trip kernel test for exporting and importing paragraph trees.
 *
 * Builds a node with paragraphs (single-level and nested), exports,
 * wipes, imports, and verifies the paragraph tree is intact on the
 * target.
 *
 * Tests both axes of complexity:
 *
 * - **Single-level paragraphs** (host node → paragraph → leaf field).
 *   Smallest case; verifies the basic export + rehydrate path.
 * - **Nested paragraphs** (host node → outer paragraph → inner
 *   paragraph → text). Verifies topological apply order and ERR
 *   postSave's automatic parent-pointer rebinding work for arbitrary
 *   depth.
 *
 * Uses raw kernel test setup — no DDEV, no contrib stack assumed.
 * Run against a real Drupal kernel with paragraphs +
 * entity_reference_revisions installed.
 */
#[Group('content_graph_paragraphs')]
#[RunTestsInSeparateProcesses]
final class ParagraphRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_paragraphs',
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'node',
    'paragraphs',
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
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system', 'paragraphs']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text Block'])->save();
    ParagraphsType::create(['id' => 'container', 'label' => 'Container'])->save();

    $this->attachTextField('paragraph', 'text_block', 'field_body');
    $this->attachParagraphField('paragraph', 'container', 'field_inner_paragraphs', [
      'text_block',
      'container',
    ]);
    $this->attachParagraphField('node', 'article', 'field_paragraphs', [
      'text_block',
      'container',
    ]);
  }

  /**
   * Single-level paragraph round-trip.
   *
   *   Article
   *     └─ field_paragraphs[0] → text_block paragraph
   *                                └─ field_body = 'hello'
   */
  public function testSingleLevelParagraphRoundTrip(): void {
    $author = $this->createAuthor();

    $paragraph = Paragraph::create([
      'type' => 'text_block',
      'field_body' => ['value' => 'hello world from the original source'],
    ]);
    $paragraph->save();
    $paragraphUuid = (string) $paragraph->uuid();

    $node = Node::create([
      'type' => 'article',
      'title' => 'single-level paragraph node',
      'uid' => $author->id(),
      'status' => 1,
      'field_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
    $node->save();
    $nodeUuid = (string) $node->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $packagePath = tempnam(sys_get_temp_dir(), 'cg-paragraphs-') . '.zip';
    if (file_exists($packagePath)) {
      unlink($packagePath);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $nodeUuid]],
        outputPath: $packagePath,
      );

      $node->delete();
      $paragraph->delete();

      $report = $this->container->get(ImportApplierInterface::class)->apply($packagePath);
      $this->assertTrue($report->completed, 'Apply must complete. Abort: ' . ($report->abortReason ?? '(none)'));

      $reloadedNode = $this->loadByUuid('node', $nodeUuid);
      $this->assertNotNull($reloadedNode);
      $this->assertSame('single-level paragraph node', (string) $reloadedNode->getTitle());

      $items = $reloadedNode->get('field_paragraphs');
      $this->assertCount(1, $items);

      $rehydratedParagraph = $items->get(0)->entity;
      $this->assertNotNull($rehydratedParagraph, 'Paragraph entity resolves from the ERR target_id.');
      $this->assertSame($paragraphUuid, (string) $rehydratedParagraph->uuid());
      $this->assertSame(
        'hello world from the original source',
        (string) $rehydratedParagraph->get('field_body')->value,
      );

      // ERR's postSave rebound the parent pointer to the new local node id.
      $this->assertSame('node', (string) $rehydratedParagraph->get('parent_type')->value);
      $this->assertSame((string) $reloadedNode->id(), (string) $rehydratedParagraph->get('parent_id')->value);
      $this->assertSame('field_paragraphs', (string) $rehydratedParagraph->get('parent_field_name')->value);
    } finally {
      if (file_exists($packagePath)) {
        unlink($packagePath);
      }
    }
  }

  /**
   * Nested paragraph round-trip.
   *
   *   Article
   *     └─ field_paragraphs[0] → container paragraph (outer)
   *                                └─ field_inner_paragraphs[0]
   *                                     → text_block paragraph (inner)
   *                                          └─ field_body = 'nested'
   *
   * Validates topological apply order: inner paragraph must land
   * before outer paragraph, outer before node.
   */
  public function testNestedParagraphRoundTrip(): void {
    $author = $this->createAuthor();

    $innerParagraph = Paragraph::create([
      'type' => 'text_block',
      'field_body' => ['value' => 'nested body content'],
    ]);
    $innerParagraph->save();
    $innerUuid = (string) $innerParagraph->uuid();

    $outerParagraph = Paragraph::create([
      'type' => 'container',
      'field_inner_paragraphs' => [
        [
          'target_id' => $innerParagraph->id(),
          'target_revision_id' => $innerParagraph->getRevisionId(),
        ],
      ],
    ]);
    $outerParagraph->save();
    $outerUuid = (string) $outerParagraph->uuid();

    $node = Node::create([
      'type' => 'article',
      'title' => 'nested paragraph node',
      'uid' => $author->id(),
      'status' => 1,
      'field_paragraphs' => [
        [
          'target_id' => $outerParagraph->id(),
          'target_revision_id' => $outerParagraph->getRevisionId(),
        ],
      ],
    ]);
    $node->save();
    $nodeUuid = (string) $node->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $packagePath = tempnam(sys_get_temp_dir(), 'cg-nested-paragraphs-') . '.zip';
    if (file_exists($packagePath)) {
      unlink($packagePath);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $nodeUuid]],
        outputPath: $packagePath,
      );

      // Wipe everything.
      $node->delete();
      $outerParagraph->delete();
      $innerParagraph->delete();

      $report = $this->container->get(ImportApplierInterface::class)->apply($packagePath);
      $this->assertTrue($report->completed, 'Nested apply must complete. Abort: ' . ($report->abortReason ?? '(none)'));

      // Verify the whole tree from the top down.
      $reloadedNode = $this->loadByUuid('node', $nodeUuid);
      $this->assertNotNull($reloadedNode);

      $outerItems = $reloadedNode->get('field_paragraphs');
      $this->assertCount(1, $outerItems);
      $rehydratedOuter = $outerItems->get(0)->entity;
      $this->assertNotNull($rehydratedOuter);
      $this->assertSame($outerUuid, (string) $rehydratedOuter->uuid());
      $this->assertSame('container', (string) $rehydratedOuter->bundle());

      $innerItems = $rehydratedOuter->get('field_inner_paragraphs');
      $this->assertCount(1, $innerItems);
      $rehydratedInner = $innerItems->get(0)->entity;
      $this->assertNotNull($rehydratedInner);
      $this->assertSame($innerUuid, (string) $rehydratedInner->uuid());
      $this->assertSame(
        'nested body content',
        (string) $rehydratedInner->get('field_body')->value,
      );

      // Both paragraphs' parent pointers rebind correctly to LOCAL ids.
      $this->assertSame('node', (string) $rehydratedOuter->get('parent_type')->value);
      $this->assertSame((string) $reloadedNode->id(), (string) $rehydratedOuter->get('parent_id')->value);
      $this->assertSame('paragraph', (string) $rehydratedInner->get('parent_type')->value);
      $this->assertSame(
        (string) $rehydratedOuter->id(),
        (string) $rehydratedInner->get('parent_id')->value,
        'Inner paragraph parent_id rebinds to the new local outer-paragraph id.',
      );
    } finally {
      if (file_exists($packagePath)) {
        unlink($packagePath);
      }
    }
  }

  /**
   * Re-applying an unchanged package is a no-op (idempotent).
   */
  public function testReapplyingUnchangedParagraphPackageIsNoOp(): void {
    $author = $this->createAuthor();
    $paragraph = Paragraph::create([
      'type' => 'text_block',
      'field_body' => ['value' => 'noop test'],
    ]);
    $paragraph->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'noop paragraph node',
      'uid' => $author->id(),
      'status' => 1,
      'field_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
    $node->save();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $packagePath = tempnam(sys_get_temp_dir(), 'cg-noop-paragraphs-') . '.zip';
    if (file_exists($packagePath)) {
      unlink($packagePath);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
        outputPath: $packagePath,
      );

      $first = $this->container->get(ImportApplierInterface::class)->apply($packagePath);
      $this->assertTrue($first->completed);

      $second = $this->container->get(ImportApplierInterface::class)->apply($packagePath);
      $this->assertTrue($second->completed);

      $counts = $second->countsBySuccess();
      $this->assertSame(0, $counts['created'] + $counts['revised'] + $counts['failed']);
      $this->assertGreaterThan(0, $counts['skipped']);
    } finally {
      if (file_exists($packagePath)) {
        unlink($packagePath);
      }
    }
  }

  /**
   * Helper: create an author with no surprises.
   */
  private function createAuthor(): User {
    $user = User::create(['name' => 'paragraph author', 'status' => 1]);
    $user->save();
    return $user;
  }

  /**
   * Helper: load an entity by UUID across any entity type.
   */
  private function loadByUuid(string $entityType, string $uuid): ?EntityInterface {
    $matches = $this->container->get('entity_type.manager')
      ->getStorage($entityType)
      ->loadByProperties(['uuid' => $uuid]);
    return reset($matches) ?: NULL;
  }

  /**
   * Helper: attach a long-text field to a bundle.
   */
  private function attachTextField(string $entityType, string $bundle, string $fieldName): void {
    FieldStorageConfig::create([
      'entity_type' => $entityType,
      'field_name' => $fieldName,
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'entity_type' => $entityType,
      'bundle' => $bundle,
      'field_name' => $fieldName,
      'label' => $fieldName,
    ])->save();
  }

  /**
   * Helper: attach an ERR field that references paragraphs.
   */
  private function attachParagraphField(string $entityType, string $bundle, string $fieldName, array $allowedBundles): void {
    FieldStorageConfig::create([
      'entity_type' => $entityType,
      'field_name' => $fieldName,
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'entity_type' => $entityType,
      'bundle' => $bundle,
      'field_name' => $fieldName,
      'label' => $fieldName,
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => [
          'target_bundles' => array_combine($allowedBundles, $allowedBundles),
        ],
      ],
    ])->save();
  }

}
