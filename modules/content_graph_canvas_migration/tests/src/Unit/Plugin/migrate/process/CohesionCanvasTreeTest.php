<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Plugin\migrate\process;

use Drupal\content_graph_canvas_migration\Convert\ComponentVersionResolverInterface;
use Drupal\content_graph_canvas_migration\Convert\InstanceConverter;
use Drupal\content_graph_canvas_migration\Convert\ReferenceValueTranslator;
use Drupal\content_graph_canvas_migration\Convert\TreeConverter;
use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingRegistryInterface;
use Drupal\content_graph_canvas_migration\Plugin\migrate\process\CohesionCanvasTree;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Plugin\migrate\process\CohesionCanvasTree
 */
#[Group('content_graph_canvas_migration')]
final class CohesionCanvasTreeTest extends TestCase {

  private const HERO_UUID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
  private const CARD_UUID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
  private const HEADING_FIELD = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';

  /**
   * Empty string in → empty array out, no exception.
   */
  public function testEmptyStringReturnsEmptyArray(): void {
    $plugin = $this->makePlugin([]);
    $this->assertSame([], $this->transform($plugin, ''));
  }

  /**
   * Invalid JSON in → empty array out.
   *
   * Migrate's row stays alive; an empty component tree is a valid
   * (if useless) destination value. The integrity verifier in Phase
   * 6.5 catches "wrote a page with zero items" cases.
   */
  public function testInvalidJsonReturnsEmptyArray(): void {
    $plugin = $this->makePlugin([]);
    $this->assertSame([], $this->transform($plugin, 'not json at all'));
  }

  /**
   * Valid JSON with no canvas array → empty array out.
   */
  public function testMissingCanvasKeyReturnsEmptyArray(): void {
    $plugin = $this->makePlugin([]);
    $payload = json_encode(['model' => []], JSON_THROW_ON_ERROR);
    $this->assertSame([], $this->transform($plugin, $payload));
  }

  /**
   * Valid JSON with one mapped component → one delta in the expected
   * Canvas component_tree field shape.
   */
  public function testSingleInstanceProducesFieldItemDelta(): void {
    $plugin = $this->makePlugin([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero', 'fields' => [self::HEADING_FIELD => 'heading']],
    ]);
    $payload = json_encode([
      'canvas' => [['uuid' => self::HERO_UUID, 'componentId' => 'cpt_hero']],
      'model' => [self::HERO_UUID => [self::HEADING_FIELD => 'Welcome']],
    ], JSON_THROW_ON_ERROR);

    $deltas = $this->transform($plugin, $payload);
    $this->assertCount(1, $deltas);
    $this->assertSame([
      'uuid' => self::HERO_UUID,
      'parent_uuid' => NULL,
      'slot' => NULL,
      'component_id' => 'sdc.haven.hero',
      'component_version' => 'v1',
      'inputs' => ['heading' => 'Welcome'],
      'label' => NULL,
    ], $deltas[0]);
  }

  /**
   * Multiple root instances produce multiple deltas in document
   * order — exactly what FieldItemList expects.
   */
  public function testMultipleInstancesProduceOrderedDeltas(): void {
    $plugin = $this->makePlugin([
      'cpt_hero' => ['canvas' => 'sdc.haven.hero'],
      'cpt_card' => ['canvas' => 'sdc.haven.card'],
    ]);
    $payload = json_encode([
      'canvas' => [
        ['uuid' => self::HERO_UUID, 'componentId' => 'cpt_hero'],
        ['uuid' => self::CARD_UUID, 'componentId' => 'cpt_card'],
      ],
      'model' => [],
    ], JSON_THROW_ON_ERROR);

    $deltas = $this->transform($plugin, $payload);
    $this->assertCount(2, $deltas);
    $this->assertSame(self::HERO_UUID, $deltas[0]['uuid']);
    $this->assertSame(self::CARD_UUID, $deltas[1]['uuid']);
    $this->assertSame('sdc.haven.hero', $deltas[0]['component_id']);
    $this->assertSame('sdc.haven.card', $deltas[1]['component_id']);
  }

  /**
   * Plugin signals multiple=true so Migrate iterates each delta into
   * the destination field instead of treating the array as a scalar.
   */
  public function testPluginSignalsMultipleValues(): void {
    $plugin = $this->makePlugin([]);
    $this->assertTrue($plugin->multiple());
  }

  private function makePlugin(array $mappings): CohesionCanvasTree {
    $registry = $this->createMock(CanvasMigrationMappingRegistryInterface::class);
    $registry->method('findBySource')
      ->willReturnCallback(function (string $builder, string $typeId) use ($mappings) {
        return isset($mappings[$typeId])
          ? $this->fakeMappingFromSpec($typeId, $mappings[$typeId])
          : NULL;
      });

    $resolver = $this->createMock(ComponentVersionResolverInterface::class);
    $resolver->method('getActiveVersion')->willReturn('v1');

    $treeConverter = new TreeConverter(
      $registry,
      new InstanceConverter(new ReferenceValueTranslator()),
      $resolver,
    );

    return new CohesionCanvasTree(
      [],
      'cohesion_canvas_tree',
      ['id' => 'cohesion_canvas_tree'],
      $treeConverter,
    );
  }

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

  private function transform(CohesionCanvasTree $plugin, string $value): array {
    $executable = $this->createMock(MigrateExecutableInterface::class);
    $row = new Row();
    return $plugin->transform($value, $executable, $row, 'components');
  }

}
