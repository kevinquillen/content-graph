<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel\Rehydrator;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Entity\EntityInterface;

/**
 * End-to-end round-trip test for Layout Builder content.
 *
 * Exports, wipes and re-imports a node with Layout Builder content,
 * exercising the full pipeline: provider edge discovery, package
 * serialization, closure walk through inline blocks, and the applier with
 * the rehydrator translating sections + block_uuid back to local block_id.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class LayoutBuilderRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'block_content',
    'content_graph',
    'content_graph_layout_builder',
    'field',
    'filter',
    'layout_builder',
    'layout_discovery',
    'node',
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
    $this->installEntitySchema('block_content');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('layout_builder', ['inline_block_usage']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['filter', 'system']);

    NodeType::create(['type' => 'landing', 'name' => 'Landing'])->save();
    BlockContentType::create(['id' => 'hero', 'label' => 'Hero'])->save();
    BlockContentType::create(['id' => 'cta', 'label' => 'CTA'])->save();
    $this->ensureLayoutField();
  }

  /**
   * Single-section, single-inline-block round-trip.
   */
  public function testSingleSectionSingleInlineBlockRoundTrip(): void {
    $author = User::create(['name' => 'rt author', 'status' => 1]);
    $author->save();

    $block = BlockContent::create([
      'type' => 'hero',
      'info' => 'Hero block',
      'reusable' => FALSE,
    ]);
    $block->save();
    $blockUuid = (string) $block->uuid();

    $section = new Section('layout_onecol', [], [
      'comp-1' => new SectionComponent('comp-1', 'content', [
        'id' => 'inline_block:hero',
        'label' => 'Hero',
        'provider' => 'layout_builder',
        'view_mode' => 'full',
        'block_id' => (int) $block->id(),
        'block_revision_id' => (int) $block->getRevisionId(),
      ]),
    ]);
    $node = Node::create([
      'type' => 'landing',
      'title' => 'round-trip node',
      'uid' => $author->id(),
      'status' => 1,
      'layout_builder__layout' => [['section' => $section]],
    ]);
    $node->save();
    $nodeUuid = (string) $node->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-lb-rt-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $nodeUuid]],
        outputPath: $output,
      );

      $node->delete();
      $block->delete();
      $author->delete();

      $report = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($report->started, 'Apply refused to start. Abort: ' . ($report->abortReason ?? '(none)'));
      $this->assertTrue(
        $report->completed,
        sprintf("Apply did not complete.\nAbort: %s\nWarnings:\n  - %s", $report->abortReason ?? '(none)', implode("\n  - ", $report->warnings ?: ['(none)'])),
      );

      $matches = $this->container->get('entity_type.manager')
        ->getStorage('node')
        ->loadByProperties(['uuid' => $nodeUuid]);
      $reloaded = reset($matches);
      $this->assertNotFalse($reloaded);

      $sections = $reloaded->get('layout_builder__layout');
      $this->assertCount(1, $sections, 'One section after round-trip.');
      $rebuilt = $sections->get(0)->getValue()['section'];
      $this->assertInstanceOf(Section::class, $rebuilt);
      $this->assertSame('layout_onecol', $rebuilt->getLayoutId());

      $components = $rebuilt->getComponents();
      $this->assertArrayHasKey('comp-1', $components);
      $component = $components['comp-1'];
      $this->assertSame('inline_block:hero', $component->getPluginId());
      $this->assertSame('content', $component->getRegion());

      $blockMatches = $this->container->get('entity_type.manager')
        ->getStorage('block_content')
        ->loadByProperties(['uuid' => $blockUuid]);
      $recreatedBlock = reset($blockMatches);
      $this->assertNotFalse($recreatedBlock, 'block_content entity must be recreated.');
      $this->assertSame((int) $recreatedBlock->id(), $component->get('configuration')['block_id']);
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Multi-section, multi-component round-trip with multiple inline blocks.
   */
  public function testMultiSectionMixedComponentRoundTrip(): void {
    $author = User::create(['name' => 'mt author', 'status' => 1]);
    $author->save();

    $blockA = BlockContent::create(['type' => 'hero', 'info' => 'A', 'reusable' => FALSE]);
    $blockA->save();
    $blockB = BlockContent::create(['type' => 'cta', 'info' => 'B', 'reusable' => FALSE]);
    $blockB->save();

    $sections = [
      new Section('layout_onecol', ['label' => 'first'], [
        'a' => $this->inlineComponent('a', $blockA, 'content', 0),
      ]),
      new Section('layout_onecol', ['label' => 'second'], [
        'b' => $this->inlineComponent('b', $blockB, 'content', 1),
        'c' => $this->inlineComponent('c', $blockA, 'content', 2),
      ]),
    ];
    $node = Node::create([
      'type' => 'landing',
      'title' => 'multi node',
      'uid' => $author->id(),
      'status' => 1,
      'layout_builder__layout' => array_map(static fn ($s) => ['section' => $s], $sections),
    ]);
    $node->save();
    $nodeUuid = (string) $node->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-lb-mt-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $nodeUuid]],
        outputPath: $output,
      );

      $node->delete();
      $blockA->delete();
      $blockB->delete();
      $author->delete();

      $report = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($report->completed, $report->abortReason ?? '');

      $matches = $this->container->get('entity_type.manager')
        ->getStorage('node')
        ->loadByProperties(['uuid' => $nodeUuid]);
      $reloaded = reset($matches);
      $rebuiltSections = $reloaded->get('layout_builder__layout');
      $this->assertCount(2, $rebuiltSections);

      $first = $rebuiltSections->get(0)->getValue()['section'];
      $this->assertSame(['label' => 'first'], $first->getLayoutSettings());
      $this->assertCount(1, $first->getComponents());

      $second = $rebuiltSections->get(1)->getValue()['section'];
      $this->assertSame(['label' => 'second'], $second->getLayoutSettings());
      $this->assertCount(2, $second->getComponents());

      $components = $second->getComponents();
      $this->assertSame(1, $components['b']->getWeight());
      $this->assertSame(2, $components['c']->getWeight());
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Re-applying the same package on an unchanged target is a no-op.
   */
  public function testReapplyUnchangedPackageProducesSkipIdentical(): void {
    $author = User::create(['name' => 'noop author', 'status' => 1]);
    $author->save();
    $block = BlockContent::create(['type' => 'hero', 'info' => 'NoOp', 'reusable' => FALSE]);
    $block->save();

    $section = new Section('layout_onecol', [], [
      'comp' => $this->inlineComponent('comp', $block, 'content', 0),
    ]);
    $node = Node::create([
      'type' => 'landing',
      'title' => 'noop node',
      'uid' => $author->id(),
      'status' => 1,
      'layout_builder__layout' => [['section' => $section]],
    ]);
    $node->save();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-lb-noop-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
        outputPath: $output,
      );

      $first = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($first->completed);

      $second = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($second->completed);
      $counts = $second->countsBySuccess();
      $this->assertSame(0, $counts['created'] + $counts['revised'] + $counts['failed'], 'Re-apply must do no work.');
      $this->assertGreaterThan(0, $counts['skipped']);
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Applying a divergent layout against an existing node cuts a new revision.
   *
   * The prior revision must keep its layout intact, the new revision
   * must become default with the packaged layout, and a different
   * inline-block UUID in the package must land as a new local block.
   */
  public function testDivergentLayoutAppliesAsNewRevision(): void {
    $author = User::create(['name' => 'rev-lb author', 'status' => 1]);
    $author->save();

    $blockPackaged = BlockContent::create([
      'type' => 'hero',
      'info' => 'Packaged Hero',
      'reusable' => FALSE,
    ]);
    $blockPackaged->save();

    $packagedSection = new Section('layout_onecol', ['label' => 'packaged'], [
      'packaged-comp' => $this->inlineComponent('packaged-comp', $blockPackaged, 'content', 0),
    ]);
    $node = Node::create([
      'type' => 'landing',
      'title' => 'rev-lb node',
      'uid' => $author->id(),
      'status' => 1,
      'layout_builder__layout' => [['section' => $packagedSection]],
    ]);
    $node->save();
    $nodeUuid = (string) $node->uuid();
    $packagedBlockUuid = (string) $blockPackaged->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-lb-rev-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $nodeUuid]],
        outputPath: $output,
      );

      // Diverge the target after export: swap the inline block for a new
      // local one and re-index so the planner sees package_hash != target_hash.
      $blockDiverged = BlockContent::create([
        'type' => 'cta',
        'info' => 'Diverged CTA',
        'reusable' => FALSE,
      ]);
      $blockDiverged->save();
      $divergedSection = new Section('layout_twocol', ['label' => 'diverged'], [
        'diverged-comp' => $this->inlineComponent('diverged-comp', $blockDiverged, 'first', 0),
      ]);
      $node->set('layout_builder__layout', [['section' => $divergedSection]]);
      $node->setTitle('locally diverged rev-lb node');
      $node->save();
      $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

      $beforeRevisions = $this->revisionIdsOf('node', $nodeUuid);
      $beforeCount = count($beforeRevisions);

      $report = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($report->completed, sprintf('Apply must complete. Abort: %s', $report->abortReason ?? '(none)'));
      $this->assertGreaterThanOrEqual(1, $report->countsBySuccess()['revised']);

      $afterRevisions = $this->revisionIdsOf('node', $nodeUuid);
      $this->assertCount($beforeCount + 1, $afterRevisions, 'Exactly one new node revision must be cut.');

      $storage = $this->container->get('entity_type.manager')->getStorage('node');
      $reloaded = $this->loadByUuid('node', $nodeUuid);
      $this->assertSame('rev-lb node', (string) $reloaded->getTitle());
      $this->assertSame(max($afterRevisions), (int) $reloaded->getRevisionId(), 'New revision is the default.');

      $currentLayout = $reloaded->get('layout_builder__layout');
      $this->assertCount(1, $currentLayout);
      $currentSection = $currentLayout->get(0)->getValue()['section'];
      $this->assertSame('layout_onecol', $currentSection->getLayoutId(), 'Default revision reflects the packaged layout.');
      $this->assertSame(['label' => 'packaged'], $currentSection->getLayoutSettings());
      $this->assertArrayHasKey('packaged-comp', $currentSection->getComponents());

      // The prior revision keeps the diverged layout intact.
      $priorRevisionId = (int) max($beforeRevisions);
      $prior = $storage->loadRevision($priorRevisionId);
      $this->assertNotNull($prior, 'Prior revision must remain loadable.');
      $priorSection = $prior->get('layout_builder__layout')->get(0)->getValue()['section'];
      $this->assertSame('layout_twocol', $priorSection->getLayoutId(), 'Prior revision keeps its diverged layout.');
      $this->assertArrayHasKey('diverged-comp', $priorSection->getComponents());

      // The packaged block_content is restored as a local entity.
      $packagedBlockMatches = $this->container->get('entity_type.manager')
        ->getStorage('block_content')
        ->loadByProperties(['uuid' => $packagedBlockUuid]);
      $this->assertNotEmpty($packagedBlockMatches, 'Packaged inline block must exist locally.');
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

  /**
   * Loads a single entity by its UUID.
   */
  private function loadByUuid(string $entityType, string $uuid): ?EntityInterface {
    $matches = $this->container->get('entity_type.manager')->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);

    return reset($matches) ?: NULL;
  }

  /**
   * Returns all revision IDs for an entity UUID in ascending order.
   */
  private function revisionIdsOf(string $entityType, string $uuid): array {
    $storage = $this->container->get('entity_type.manager')->getStorage($entityType);
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('uuid', $uuid)
      ->sort('vid', 'ASC')
      ->execute();
    return array_map('intval', array_keys($ids));
  }

  /**
   * Builds an inline_block SectionComponent for the given block.
   */
  private function inlineComponent(string $uuid, BlockContent $block, string $region, int $weight): SectionComponent {
    $component = new SectionComponent($uuid, $region, [
      'id' => 'inline_block:' . $block->bundle(),
      'label' => $block->label(),
      'provider' => 'layout_builder',
      'block_id' => (int) $block->id(),
      'block_revision_id' => (int) $block->getRevisionId(),
    ]);
    $component->setWeight($weight);
    return $component;
  }

  /**
   * Creates the layout_builder__layout field on the landing bundle.
   */
  private function ensureLayoutField(): void {
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'layout_builder__layout',
      'type' => 'layout_section',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'landing',
      'field_name' => 'layout_builder__layout',
      'label' => 'Layout',
    ])->save();
  }

}
