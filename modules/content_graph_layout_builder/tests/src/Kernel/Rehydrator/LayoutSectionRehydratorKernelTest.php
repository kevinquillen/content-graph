<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel\Rehydrator;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Kernel-level integration test for LayoutSectionRehydrator.
 *
 * Bridges the gap between unit tests (no Drupal) and round-trip tests
 * (full package pipeline) by exercising the rehydrator's output
 * against real entity storage: synthesize a packaged layout, feed
 * through the rehydrator, set the resulting values on a real node,
 * save, reload, assert the layout came back intact.
 *
 * Catches bugs that mock-based unit tests miss — e.g., Drupal's
 * layout_section field setter quietly rejecting a malformed Section
 * value object.
 */
#[Group('content_graph')]
final class LayoutSectionRehydratorKernelTest extends KernelTestBase {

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
    $this->installConfig(['filter', 'system']);
  }

  /**
   * Rehydrated values, set on a node, persist across save+reload.
   */
  public function testRehydratedValuesSurviveSaveAndReload(): void {
    $this->markTestIncomplete('Implement when LayoutSectionRehydrator lands.');
  }

  /**
   * inline_block components, after rehydration + save, point at the
   * local block_content entity (block_id matches the loaded entity id).
   */
  public function testInlineBlockReferencesResolveOnTheTarget(): void {
    $this->markTestIncomplete('Create local block_content fixture, feed inline_block payload referencing its uuid, assert post-save block_id matches.');
  }

  /**
   * Setting the rehydrated values on a node and reloading produces the
   * same packaged JSON via LayoutBuilderProvider::serializeForPackage,
   * proving the round-trip is symmetric.
   */
  public function testSerializeAfterRehydrateMatchesOriginalPayload(): void {
    $this->markTestIncomplete('Symmetric serialize -> rehydrate -> serialize should produce identical structures.');
  }

}
