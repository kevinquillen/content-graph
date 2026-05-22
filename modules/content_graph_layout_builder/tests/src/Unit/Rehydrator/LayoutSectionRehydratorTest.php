<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Unit\Rehydrator;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for LayoutSectionRehydrator (no Drupal bootstrap).
 *
 * Each test uses mocked EntityMatcher + EntityTypeManager and a
 * synthetic packaged payload. Verifies the rehydrator emits the right
 * Section / SectionComponent objects, resolves block UUIDs to local
 * IDs, and degrades safely on bad inputs.
 *
 * @see \Drupal\content_graph_layout_builder\Rehydrator\LayoutSectionRehydrator
 */
#[Group('content_graph')]
final class LayoutSectionRehydratorTest extends UnitTestCase {

  /**
   * supportsFieldType returns TRUE only for layout_section.
   */
  public function testSupportsFieldType(): void {
    $this->markTestIncomplete('Implement once LayoutSectionRehydrator is in place.');
  }

  /**
   * inline_block components resolve block_uuid -> block_id and drop the uuid.
   */
  public function testInlineBlockResolvesUuidToLocalBlockId(): void {
    $this->markTestIncomplete('Build a mock matcher returning a block with id/revision, assert configuration translation.');
  }

  /**
   * block_content:UUID components pass through unchanged.
   *
   * The reusable form already carries the UUID in the plugin id;
   * Drupal core resolves it at runtime.
   */
  public function testBlockContentReusableComponentPassesThrough(): void {
    $this->markTestIncomplete('Synthesize a block_content:UUID component; assert configuration is untouched.');
  }

  /**
   * field_block and views_block components pass through.
   *
   * These reference either the host entity itself or config; the
   * rehydrator leaves them alone.
   */
  public function testFieldBlockAndViewsBlockPassThrough(): void {
    $this->markTestIncomplete('Synthesize field_block + views_block components, assert no transformation.');
  }

  /**
   * Components with unknown plugin families drop with a warning.
   */
  public function testUnknownPluginIdDropsComponentWithWarning(): void {
    $this->markTestIncomplete('Emit a custom plugin id, assert component absent from output and warning string contains the plugin id.');
  }

  /**
   * Inline blocks whose block_uuid is absent on target drop with a warning.
   */
  public function testMissingInlineBlockDropsComponentWithWarning(): void {
    $this->markTestIncomplete('Matcher returns NULL for the uuid; assert component is dropped, warning mentions the uuid.');
  }

  /**
   * Section without layout_id is skipped entirely with a warning.
   */
  public function testSectionMissingLayoutIdIsSkipped(): void {
    $this->markTestIncomplete('Pass a section payload with no layout_id; assert it does not appear in values, warning emitted.');
  }

  /**
   * Section ordering and component ordering are preserved.
   */
  public function testSectionAndComponentOrderingPreserved(): void {
    $this->markTestIncomplete('Multi-section, multi-component payload — assert getComponents() return order matches payload order by weight.');
  }

  /**
   * Component weight survives rehydration.
   */
  public function testComponentWeightSurvives(): void {
    $this->markTestIncomplete('Assert SectionComponent->getWeight() matches the input weight after rehydration.');
  }

}
