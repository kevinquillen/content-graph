<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Mapping;

use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingRegistry;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingRegistry
 */
#[Group('content_graph_canvas_migration')]
final class CanvasMigrationMappingRegistryTest extends TestCase {

  public function testFindBySourceReturnsMatch(): void {
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'cpt_hero', 'sdc.haven.hero'),
      $this->fakeMapping('cohesion', 'cpt_card', 'sdc.haven.card'),
    ]);
    $result = $registry->findBySource('cohesion', 'cpt_hero');
    $this->assertNotNull($result);
    $this->assertSame('sdc.haven.hero', $result->getCanvasComponentId());
  }

  public function testFindBySourceReturnsNullOnMiss(): void {
    $registry = $this->makeRegistry([]);
    $this->assertNull($registry->findBySource('cohesion', 'cpt_missing'));
  }

  public function testFindBySourceIsBuilderScoped(): void {
    // Two builders define mappings with the same source_type_id; they
    // must not collide. The registry keys by (builder, type) pair.
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'hero', 'sdc.haven.hero_cohesion'),
      $this->fakeMapping('paragraphs', 'hero', 'sdc.haven.hero_paragraphs'),
    ]);
    $this->assertSame('sdc.haven.hero_cohesion', $registry->findBySource('cohesion', 'hero')?->getCanvasComponentId());
    $this->assertSame('sdc.haven.hero_paragraphs', $registry->findBySource('paragraphs', 'hero')?->getCanvasComponentId());
  }

  public function testAllForReturnsScopedToBuilder(): void {
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'cpt_hero', 'sdc.haven.hero'),
      $this->fakeMapping('cohesion', 'cpt_card', 'sdc.haven.card'),
      $this->fakeMapping('paragraphs', 'text', 'sdc.haven.text'),
    ]);
    $cohesionOnly = $registry->allFor('cohesion');
    $this->assertSame(['cpt_hero', 'cpt_card'], array_keys($cohesionOnly));
    $paragraphsOnly = $registry->allFor('paragraphs');
    $this->assertSame(['text'], array_keys($paragraphsOnly));
  }

  public function testAllForReturnsEmptyForUnknownBuilder(): void {
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'cpt_hero', 'sdc.haven.hero'),
    ]);
    $this->assertSame([], $registry->allFor('bricks'));
  }

  public function testMissingForReportsUnmappedIdsScopedToBuilder(): void {
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'cpt_hero', 'sdc.haven.hero'),
    ]);
    $missing = $registry->missingFor('cohesion', ['cpt_hero', 'cpt_card', 'cpt_footer']);
    $this->assertSame(['cpt_card', 'cpt_footer'], $missing);
  }

  public function testMissingForDeduplicatesInput(): void {
    $registry = $this->makeRegistry([]);
    $missing = $registry->missingFor('cohesion', ['cpt_card', 'cpt_card', 'cpt_footer']);
    $this->assertSame(['cpt_card', 'cpt_footer'], $missing);
  }

  public function testMissingForEmptyListReturnsEmpty(): void {
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'cpt_hero', 'sdc.haven.hero'),
    ]);
    $this->assertSame([], $registry->missingFor('cohesion', []));
  }

  public function testMappingsWithEmptyIdentifiersAreSkipped(): void {
    // Defensive: a misconfigured mapping with empty builder or empty
    // type id must not be returnable from the registry.
    $registry = $this->makeRegistry([
      $this->fakeMapping('cohesion', 'good', 'sdc.x'),
      $this->fakeMapping('cohesion', '', 'sdc.y'),
      $this->fakeMapping('', 'orphan_builder', 'sdc.z'),
    ]);
    $this->assertCount(1, $registry->allFor('cohesion'));
  }

  /**
   * @param list<CanvasMigrationMappingInterface> $mappings
   */
  private function makeRegistry(array $mappings): CanvasMigrationMappingRegistry {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn($mappings);
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->with('canvas_migration_mapping')->willReturn($storage);
    return new CanvasMigrationMappingRegistry($etm);
  }

  private function fakeMapping(string $builder, string $sourceId, string $canvasId): CanvasMigrationMappingInterface {
    $m = $this->createMock(CanvasMigrationMappingInterface::class);
    $m->method('getSourceBuilder')->willReturn($builder);
    $m->method('getSourceTypeId')->willReturn($sourceId);
    $m->method('getCanvasComponentId')->willReturn($canvasId);
    return $m;
  }

}
