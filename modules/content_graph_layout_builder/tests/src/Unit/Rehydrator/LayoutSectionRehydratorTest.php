<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Unit\Rehydrator;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph_layout_builder\Rehydrator\LayoutSectionRehydrator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for LayoutSectionRehydrator (no Drupal bootstrap).
 *
 * Mocks EntityMatcher and synthesizes packaged payloads, then asserts
 * the rehydrator produces correctly-constructed Section /
 * SectionComponent objects, resolves inline-block UUIDs to local IDs,
 * and degrades gracefully on bad inputs.
 *
 * testInlineBlockResolvesUuidToLocalBlockId lives in the kernel test class
 * because satisfying EntityInterface's static methods (load / loadMultiple /
 * create) from an anonymous test stub is painful, and the resolution path is
 * more meaningfully exercised against real block_content storage.
 */
#[Group('content_graph')]
final class LayoutSectionRehydratorTest extends UnitTestCase {

  /**
   * SupportsFieldType returns TRUE only for layout_section.
   */
  public function testSupportsFieldType(): void {
    $rehydrator = $this->buildRehydrator();
    $this->assertTrue($rehydrator->supportsFieldType('layout_section'));
    $this->assertFalse($rehydrator->supportsFieldType('text_long'));
    $this->assertFalse($rehydrator->supportsFieldType('entity_reference'));
  }

  /**
   * Block_content:UUID components pass through unchanged.
   */
  public function testBlockContentReusableComponentPassesThrough(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $matcher->expects($this->never())->method('match');

    $rehydrator = new LayoutSectionRehydrator($matcher);
    $result = $rehydrator->rehydrate('layout_builder__layout', [
      $this->sectionPayload('layout_onecol', [
        [
          'uuid' => 'comp-2',
          'plugin_id' => 'block_content:aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
          'region' => 'content',
          'weight' => 0,
          'configuration' => [
            'id' => 'block_content:aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'label' => 'Reusable',
            'provider' => 'block_content',
          ],
        ],
      ]),
    ]);

    $this->assertSame([], $result['warnings']);
    $section = $result['values'][0]['section'];
    $component = $section->getComponents()['comp-2'];
    $this->assertSame([
      'id' => 'block_content:aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
      'label' => 'Reusable',
      'provider' => 'block_content',
    ], $component->get('configuration'));
  }

  /**
   * Field_block and views_block components pass through.
   */
  public function testFieldBlockAndViewsBlockPassThrough(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $matcher->expects($this->never())->method('match');
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      $this->sectionPayload('layout_onecol', [
        [
          'uuid' => 'comp-field',
          'plugin_id' => 'field_block:node:landing:title',
          'region' => 'content',
          'weight' => 0,
          'configuration' => ['label_display' => '0'],
        ],
        [
          'uuid' => 'comp-views',
          'plugin_id' => 'views_block:related-block_1',
          'region' => 'content',
          'weight' => 1,
          'configuration' => ['items_per_page' => 3],
        ],
      ]),
    ]);

    $this->assertSame([], $result['warnings']);
    $section = $result['values'][0]['section'];
    $components = $section->getComponents();
    $this->assertSame(['label_display' => '0'], $components['comp-field']->get('configuration'));
    $this->assertSame(['items_per_page' => 3], $components['comp-views']->get('configuration'));
  }

  /**
   * Components with unknown plugin families pass through but emit a warning.
   */
  public function testUnknownPluginIdEmitsWarningButPasses(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      $this->sectionPayload('layout_onecol', [
        [
          'uuid' => 'comp-x',
          'plugin_id' => 'custom_block_plugin:something',
          'region' => 'content',
          'weight' => 0,
          'configuration' => ['some_setting' => 'value'],
        ],
      ]),
    ]);

    $this->assertNotEmpty($result['warnings']);
    $this->assertStringContainsString('Unknown plugin family "custom_block_plugin"', $result['warnings'][0]);
    $section = $result['values'][0]['section'];
    $this->assertArrayHasKey('comp-x', $section->getComponents(), 'Unknown plugins still apply with config intact.');
  }

  /**
   * Inline blocks whose block_uuid is absent on target drop with a warning.
   */
  public function testMissingInlineBlockDropsComponentWithWarning(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $matcher->expects($this->once())
      ->method('match')
      ->with('block_content', 'missing-uuid')
      ->willReturn(NULL);

    $rehydrator = new LayoutSectionRehydrator($matcher);
    $result = $rehydrator->rehydrate('layout_builder__layout', [
      $this->sectionPayload('layout_onecol', [
        $this->inlineBlockComponent('comp-missing', 'missing-uuid'),
      ]),
    ]);

    $this->assertNotEmpty($result['warnings']);
    $this->assertStringContainsString('missing-uuid', $result['warnings'][0]);
    $section = $result['values'][0]['section'];
    $this->assertSame([], $section->getComponents(), 'Component is dropped when its inline block cannot resolve.');
  }

  /**
   * Section without layout_id is skipped entirely with a warning.
   */
  public function testSectionMissingLayoutIdIsSkipped(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      [
        'layout_settings' => [],
        'components' => [],
      ],
    ]);

    $this->assertSame([], $result['values']);
    $this->assertNotEmpty($result['warnings']);
    $this->assertStringContainsString('missing layout_id', $result['warnings'][0]);
  }

  /**
   * Multiple sections preserve their order through rehydration.
   */
  public function testSectionAndComponentOrderingPreserved(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      $this->sectionPayload('layout_onecol', []),
      $this->sectionPayload('layout_twocol', []),
      $this->sectionPayload('layout_threecol_25_50_25', []),
    ]);

    $this->assertCount(3, $result['values']);
    $this->assertSame('layout_onecol', $result['values'][0]['section']->getLayoutId());
    $this->assertSame('layout_twocol', $result['values'][1]['section']->getLayoutId());
    $this->assertSame('layout_threecol_25_50_25', $result['values'][2]['section']->getLayoutId());
  }

  /**
   * Component weight survives rehydration.
   */
  public function testComponentWeightSurvives(): void {
    $matcher = $this->createMock(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      $this->sectionPayload('layout_onecol', [
        [
          'uuid' => 'a',
          'plugin_id' => 'field_block:node:landing:title',
          'region' => 'content',
          'weight' => 7,
          'configuration' => [],
        ],
        [
          'uuid' => 'b',
          'plugin_id' => 'field_block:node:landing:body',
          'region' => 'content',
          'weight' => 2,
          'configuration' => [],
        ],
      ]),
    ]);

    $components = $result['values'][0]['section']->getComponents();
    $this->assertSame(7, $components['a']->getWeight());
    $this->assertSame(2, $components['b']->getWeight());
  }

  /**
   * Builds a portable section payload from the given components.
   */
  private function sectionPayload(string $layoutId, array $components, array $layoutSettings = []): array {
    return [
      'layout_id' => $layoutId,
      'layout_settings' => $layoutSettings,
      'components' => $components,
    ];
  }

  /**
   * Builds a portable inline_block component payload.
   */
  private function inlineBlockComponent(string $uuid, string $blockUuid, array $extraConfig = []): array {
    return [
      'uuid' => $uuid,
      'plugin_id' => 'inline_block:hero',
      'region' => 'content',
      'weight' => 0,
      'configuration' => [
        'id' => 'inline_block:hero',
        'provider' => 'layout_builder',
        'block_uuid' => $blockUuid,
      ] + $extraConfig,
    ];
  }

  /**
   * Builds a rehydrator backed by a mocked entity matcher.
   */
  private function buildRehydrator(): LayoutSectionRehydrator {
    return new LayoutSectionRehydrator($this->createMock(EntityMatcherInterface::class));
  }

}
