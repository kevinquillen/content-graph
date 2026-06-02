<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Convert;

use Drupal\content_graph_canvas_migration\Convert\ComponentVersionResolverInterface;
use Drupal\content_graph_canvas_migration\Convert\InstanceConverter;
use Drupal\content_graph_canvas_migration\Convert\ReferenceValueTranslator;
use Drupal\content_graph_canvas_migration\Convert\TreeConverter;
use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingRegistryInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Convert\TreeConverter
 */
#[Group('content_graph_canvas_migration')]
final class TreeConverterTest extends TestCase {

  private const HERO_UUID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
  private const CTA_UUID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
  private const CARD_UUID = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
  private const DROPZONE_UUID = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
  private const HEADING_FIELD = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';

  /**
   * Single root component with a scalar field maps cleanly.
   */
  public function testSingleRootInstance(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero', 'fields' => [self::HEADING_FIELD => 'heading']],
    ]);
    $result = $converter->convert(
      canvas: [
        ['uuid' => self::HERO_UUID, 'componentId' => 'cpt_hero'],
      ],
      model: [
        self::HERO_UUID => [self::HEADING_FIELD => 'Welcome'],
      ],
    );
    $this->assertCount(1, $result->items);
    $item = $result->items[0];
    $this->assertSame(self::HERO_UUID, $item->uuid);
    $this->assertNull($item->parentUuid);
    $this->assertNull($item->slot);
    $this->assertSame('sdc.haven.hero', $item->componentId);
    $this->assertSame('v1', $item->componentVersion);
    $this->assertSame(['heading' => 'Welcome'], $item->inputs);
    $this->assertTrue($result->isClean());
  }

  /**
   * Two root instances side-by-side both get parent_uuid=null and
   * appear in document order.
   */
  public function testMultipleRootInstances(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero'],
      'cpt_card' => ['canvas' => 'sdc.haven.card'],
    ]);
    $result = $converter->convert(
      canvas: [
        ['uuid' => self::HERO_UUID, 'componentId' => 'cpt_hero'],
        ['uuid' => self::CARD_UUID, 'componentId' => 'cpt_card'],
      ],
      model: [],
    );
    $this->assertCount(2, $result->items);
    $this->assertSame(self::HERO_UUID, $result->items[0]->uuid);
    $this->assertSame(self::CARD_UUID, $result->items[1]->uuid);
    foreach ($result->items as $item) {
      $this->assertNull($item->parentUuid);
    }
  }

  /**
   * Nested instance via a dropzone gets parent_uuid and slot
   * resolved from the parent's slot_mapping.
   */
  public function testNestedInstanceViaDropzoneResolvesSlot(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => [
        'canvas' => 'sdc.haven.hero',
        'slots' => [self::DROPZONE_UUID => 'cta_area'],
      ],
      'cpt_cta' => ['canvas' => 'sdc.haven.cta'],
    ]);
    $result = $converter->convert(
      canvas: [
        [
          'uuid' => self::HERO_UUID,
          'componentId' => 'cpt_hero',
          'children' => [
            [
              'uuid' => self::DROPZONE_UUID,
              'type' => 'dropzone',
              'children' => [
                ['uuid' => self::CTA_UUID, 'componentId' => 'cpt_cta'],
              ],
            ],
          ],
        ],
      ],
      model: [],
    );
    $this->assertCount(2, $result->items);
    $this->assertSame(self::HERO_UUID, $result->items[0]->uuid);
    $cta = $result->items[1];
    $this->assertSame(self::CTA_UUID, $cta->uuid);
    $this->assertSame(self::HERO_UUID, $cta->parentUuid);
    $this->assertSame('cta_area', $cta->slot);
  }

  /**
   * Dropzone without a slot_mapping entry falls back to 'default'
   * with a warning so the operator sees the gap.
   */
  public function testUnmappedDropzoneFallsBackToDefaultWithWarning(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero', 'slots' => []],
      'cpt_cta' => ['canvas' => 'sdc.haven.cta'],
    ]);
    $result = $converter->convert(
      canvas: [
        [
          'uuid' => self::HERO_UUID,
          'componentId' => 'cpt_hero',
          'children' => [
            [
              'uuid' => self::DROPZONE_UUID,
              'type' => 'dropzone',
              'children' => [
                ['uuid' => self::CTA_UUID, 'componentId' => 'cpt_cta'],
              ],
            ],
          ],
        ],
      ],
      model: [],
    );
    $this->assertSame('default', $result->items[1]->slot);
    $this->assertNotEmpty($result->warnings);
    $this->assertStringContainsString('slot_mapping', $result->warnings[0]);
  }

  /**
   * Direct child instances (no dropzone wrapper) get slot=default
   * without any warning — common Cohesion shape for simple nesting.
   */
  public function testDirectChildInstanceGetsDefaultSlot(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero'],
      'cpt_cta' => ['canvas' => 'sdc.haven.cta'],
    ]);
    $result = $converter->convert(
      canvas: [
        [
          'uuid' => self::HERO_UUID,
          'componentId' => 'cpt_hero',
          'children' => [
            ['uuid' => self::CTA_UUID, 'componentId' => 'cpt_cta'],
          ],
        ],
      ],
      model: [],
    );
    $this->assertCount(2, $result->items);
    $this->assertSame('default', $result->items[1]->slot);
    $this->assertSame(self::HERO_UUID, $result->items[1]->parentUuid);
    $this->assertSame([], $result->warnings);
  }

  /**
   * Unmapped componentId is dropped from the output and recorded
   * in unmappedInstances. Descendants of an unmapped instance are
   * also recorded so operator sees the full drop scope.
   */
  public function testUnmappedInstanceIsDroppedWithDescendantScope(): void {
    $converter = $this->makeConverter([
      // cpt_hero NOT in mapping registry
      'cpt_cta' => ['canvas' => 'sdc.haven.cta'],
    ]);
    $result = $converter->convert(
      canvas: [
        [
          'uuid' => self::HERO_UUID,
          'componentId' => 'cpt_hero',
          'children' => [
            ['uuid' => self::CTA_UUID, 'componentId' => 'cpt_cta'],
          ],
        ],
      ],
      model: [],
    );
    $this->assertSame([], $result->items);
    $this->assertCount(2, $result->unmappedInstances);
    $this->assertSame(self::HERO_UUID, $result->unmappedInstances[0]['uuid']);
    $this->assertSame('no_mapping', $result->unmappedInstances[0]['reason']);
    $this->assertSame(self::CTA_UUID, $result->unmappedInstances[1]['uuid']);
    $this->assertSame('descendant_of_unmapped', $result->unmappedInstances[1]['reason']);
  }

  /**
   * Version resolver returning NULL for a target Canvas Component
   * produces a tree item with componentVersion=null AND a warning.
   * Phase 6's verifier catches it later.
   */
  public function testMissingVersionEmitsWarningAndNullVersion(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero'],
    ], versions: []);
    $result = $converter->convert(
      canvas: [['uuid' => self::HERO_UUID, 'componentId' => 'cpt_hero']],
      model: [],
    );
    $this->assertNull($result->items[0]->componentVersion);
    $this->assertNotEmpty($result->warnings);
    $this->assertStringContainsString('not found on target', $result->warnings[0]);
  }

  /**
   * Empty canvas array is harmless — empty result, no warnings.
   */
  public function testEmptyCanvasReturnsEmptyResult(): void {
    $converter = $this->makeConverter([]);
    $result = $converter->convert(canvas: [], model: []);
    $this->assertSame([], $result->items);
    $this->assertSame([], $result->unmappedInstances);
    $this->assertTrue($result->isClean());
  }

  /**
   * Malformed node (missing uuid or componentId) is skipped with
   * a warning rather than crashing the conversion.
   */
  public function testMalformedNodeIsSkippedWithWarning(): void {
    $converter = $this->makeConverter([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero'],
    ]);
    $result = $converter->convert(
      canvas: [
        ['componentId' => 'cpt_hero'], // missing uuid
        ['uuid' => self::HERO_UUID, 'componentId' => 'cpt_hero'], // valid
      ],
      model: [],
    );
    $this->assertCount(1, $result->items);
    $this->assertNotEmpty($result->warnings);
    $this->assertStringContainsString('Malformed', $result->warnings[0]);
  }

  /**
   * Builds a TreeConverter with mocked dependencies.
   *
   * @param array<string, array{
   *   canvas: string,
   *   fields?: array<string, string>,
   *   slots?: array<string, string>,
   * }> $mappings
   *   Map of source componentId → mapping config.
   * @param array<string, string>|null $versions
   *   Map of canvas_component_id → version hash. Defaults to a
   *   single 'v1' returned for any lookup. Pass [] for no versions.
   */
  private function makeConverter(array $mappings, ?array $versions = NULL): TreeConverter {
    $registry = $this->createMock(CanvasMigrationMappingRegistryInterface::class);
    $registry->method('findBySource')
      ->willReturnCallback(function (string $builder, string $typeId) use ($mappings) {
        return isset($mappings[$typeId])
          ? $this->fakeMappingFromSpec($typeId, $mappings[$typeId])
          : NULL;
      });

    $resolver = $this->createMock(ComponentVersionResolverInterface::class);
    if ($versions === NULL) {
      $resolver->method('getActiveVersion')->willReturn('v1');
    }
    else {
      $resolver->method('getActiveVersion')
        ->willReturnCallback(static fn (string $id) => $versions[$id] ?? NULL);
    }

    return new TreeConverter(
      $registry,
      new InstanceConverter(new ReferenceValueTranslator()),
      $resolver,
    );
  }

  /**
   * @param array{canvas: string, fields?: array<string, string>, slots?: array<string, string>} $spec
   */
  private function fakeMappingFromSpec(string $sourceTypeId, array $spec): CanvasMigrationMappingInterface {
    $m = $this->createMock(CanvasMigrationMappingInterface::class);
    $m->method('getSourceBuilder')->willReturn('cohesion');
    $m->method('getSourceTypeId')->willReturn($sourceTypeId);
    $m->method('getCanvasComponentId')->willReturn($spec['canvas']);
    $m->method('getFieldMapping')->willReturn($spec['fields'] ?? []);
    $m->method('getSlotMapping')->willReturn($spec['slots'] ?? []);
    $m->method('getPropDefaults')->willReturn([]);
    return $m;
  }

}
