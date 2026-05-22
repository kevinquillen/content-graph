<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel\Rehydrator;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * End-to-end test: export -> wipe -> import a node with Layout Builder.
 *
 * Stitches the full pipeline together to catch integration bugs:
 *
 *   1. Build a node with a layout_section field holding multiple
 *      sections and components (mix of inline_block and
 *      block_content:UUID).
 *   2. Index the closure.
 *   3. Call ContentPackageBuilder->build($zipPath).
 *   4. Wipe target-side entities (node + blocks).
 *   5. Call ImportApplier->apply($zipPath).
 *   6. Reload the recreated node and assert:
 *        - section count matches original
 *        - per section: layout_id, layout_settings, component count
 *        - per component: uuid, plugin_id, region, weight
 *        - inline_block components resolve to recreated block_content
 *          entities (block_id is non-zero, points at the right block)
 *
 * If any assertion fails, the rehydrator either dropped state or
 * mis-translated a reference; the test name pinpoints which.
 */
#[Group('content_graph')]
final class LayoutBuilderRoundTripTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'block_content',
    'content_graph',
    'content_graph_layout_builder',
    'content_graph_user',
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
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['filter', 'system']);
  }

  /**
   * Round-trip: a single-section, single-inline-block layout.
   */
  public function testSingleSectionSingleInlineBlockRoundTrip(): void {
    $this->markTestIncomplete('Implement when LayoutSectionRehydrator + supporting fixtures land.');
  }

  /**
   * Round-trip: multi-section, multi-component layout with mixed
   * inline and reusable blocks.
   */
  public function testMultiSectionMixedComponentRoundTrip(): void {
    $this->markTestIncomplete('Cover ordering, weight, and plugin_id variety.');
  }

  /**
   * Round-trip: re-applying the same package is a no-op (skip_identical).
   *
   * The hash must include layout state so the planner correctly emits
   * skip_identical on unchanged layouts.
   */
  public function testReapplyUnchangedPackageProducesSkipIdentical(): void {
    $this->markTestIncomplete('Cover the planner-side recognition that an unchanged layout means an unchanged content_hash.');
  }

  /**
   * Failure mode: a packaged inline block whose block_content payload
   * is missing from the zip leaves the layout component absent and
   * surfaces a warning.
   */
  public function testMissingBlockContentInPackageDegradesGracefully(): void {
    $this->markTestIncomplete('Hand-craft a tampered package missing the block_content entity; assert warning and surviving entity layout.');
  }

}
