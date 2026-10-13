<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\Inventory\InventoryGeneratorInterface;
use Drupal\content_graph\Inventory\InventoryReport;
use Drupal\content_graph\Inventory\InventorySection;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Layout Builder inventory counts inline blocks in use.
 *
 * "Inline blocks by bundle" used to count every block_content row. That
 * included reusable blocks, which are not inline at all, and inline blocks
 * an earlier revision of a layout placed and a later one replaced, which
 * Layout Builder keeps for the old revision. The fixture has one of each:
 * the current layout places a hero and a CTA inline, its first revision
 * placed a different CTA, and a reusable hero is placed as well.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class InlineBlockInventoryCountsTest extends KernelTestBase {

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
    $this->installSchema('layout_builder', ['inline_block_usage']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['filter', 'system']);

    NodeType::create(['type' => 'landing', 'name' => 'Landing'])->save();
    BlockContentType::create(['id' => 'hero', 'label' => 'Hero'])->save();
    BlockContentType::create(['id' => 'cta', 'label' => 'CTA'])->save();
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
    ])->save();
  }

  /**
   * Only inline blocks the current layout places are counted.
   */
  public function testInlineBlocksAreCountedFromTheCurrentLayoutOnly(): void {
    $hero = $this->block('hero', FALSE);
    $replacedCta = $this->block('cta', FALSE);
    $currentCta = $this->block('cta', FALSE);
    $reusable = $this->block('hero', TRUE);

    $node = Node::create([
      'type' => 'landing',
      'title' => 'Landing page',
      'status' => 1,
      'layout_builder__layout' => $this->layout($hero, $replacedCta, $reusable),
    ]);
    $node->save();
    $node->setNewRevision();
    $node->set('layout_builder__layout', $this->layout($hero, $currentCta, $reusable));
    $node->save();

    $indexer = $this->container->get('content_graph.indexer');
    foreach ($this->container->get('entity_type.manager')->getStorage('block_content')->loadMultiple() as $block) {
      $indexer->indexEntity($block);
    }
    $indexer->indexKnownRevisions($node);

    $this->assertSame(4, $this->blockRows(), 'Precondition: every block keeps its row.');

    $section = $this->section('Inline blocks by bundle');
    $this->assertSame(['cta' => 1, 'hero' => 1], $this->counts($section));
    $this->assertStringContainsString('2 inline blocks are placed in current layouts, out of 4 block_content entities indexed.', (string) $this->report()->sections[0]->summary);
  }

  /**
   * Builds a layout placing a hero and a CTA inline, and a reusable block.
   */
  private function layout(BlockContent $hero, BlockContent $cta, BlockContent $reusable): array {
    return [['section' => $this->layoutSection([$this->inline($hero), $this->inline($cta), $this->reusable($reusable)])]];
  }

  /**
   * Builds a one-column section from components.
   *
   * @param list<\Drupal\layout_builder\SectionComponent> $components
   *   The components, in order.
   */
  private function layoutSection(array $components): Section {
    $keyed = [];
    foreach ($components as $component) {
      $keyed[$component->getUuid()] = $component;
    }

    return new Section('layout_onecol', [], $keyed);
  }

  /**
   * Places a block inline, the way Layout Builder stores it.
   */
  private function inline(BlockContent $block): SectionComponent {
    return new SectionComponent('inline-' . $block->id(), 'content', [
      'id' => 'inline_block:' . $block->bundle(),
      'label' => $block->label(),
      'provider' => 'layout_builder',
      'view_mode' => 'full',
      'block_id' => (int) $block->id(),
      'block_revision_id' => (int) $block->getRevisionId(),
    ]);
  }

  /**
   * Places a reusable block by its UUID.
   */
  private function reusable(BlockContent $block): SectionComponent {
    return new SectionComponent('reusable-' . $block->id(), 'content', [
      'id' => 'block_content:' . $block->uuid(),
      'label' => $block->label(),
      'provider' => 'block_content',
    ]);
  }

  /**
   * Creates and saves a block.
   */
  private function block(string $bundle, bool $reusable): BlockContent {
    $block = BlockContent::create(['type' => $bundle, 'info' => $bundle . ' block', 'reusable' => $reusable]);
    $block->save();

    return $block;
  }

  /**
   * Counts the block_content rows in the projection.
   */
  private function blockRows(): int {
    return (int) $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', 'block_content')
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Generates the Layout Builder report.
   */
  private function report(): InventoryReport {
    return $this->container->get(InventoryGeneratorInterface::class)->generate('layout_builder');
  }

  /**
   * Returns one section of the Layout Builder report.
   */
  private function section(string $title): InventorySection {
    foreach ($this->report()->sections as $section) {
      if ($section->title === $title) {
        return $section;
      }
    }

    $this->fail(sprintf('No "%s" section.', $title));
  }

  /**
   * Returns a frequency section's rows as identifier => count.
   *
   * @return array<string, int>
   *   The counts, sorted by identifier.
   */
  private function counts(InventorySection $section): array {
    $counts = [];
    foreach ($section->rows as [$identifier, $count]) {
      $counts[(string) $identifier] = (int) $count;
    }
    ksort($counts);

    return $counts;
  }

}
