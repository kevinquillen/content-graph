<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_cohesion_to_canvas\Unit\Mapping;

use Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingInterface;
use Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingRegistry;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_cohesion_to_canvas\Mapping\CohesionToCanvasMappingRegistry
 */
#[Group('content_graph_cohesion_to_canvas')]
final class CohesionToCanvasMappingRegistryTest extends TestCase {

  public function testFindByCohesionComponentIdReturnsMatch(): void {
    $registry = $this->makeRegistry([
      'cpt_hero' => $this->fakeMapping('cpt_hero', 'sdc.haven.hero'),
      'cpt_card' => $this->fakeMapping('cpt_card', 'sdc.haven.card'),
    ]);
    $result = $registry->findByCohesionComponentId('cpt_hero');
    $this->assertNotNull($result);
    $this->assertSame('sdc.haven.hero', $result->getCanvasComponentId());
  }

  public function testFindByCohesionComponentIdReturnsNullOnMiss(): void {
    $registry = $this->makeRegistry([]);
    $this->assertNull($registry->findByCohesionComponentId('cpt_missing'));
  }

  public function testAllReturnsEverythingIndexedByCohesionId(): void {
    $registry = $this->makeRegistry([
      'cpt_hero' => $this->fakeMapping('cpt_hero', 'sdc.haven.hero'),
      'cpt_card' => $this->fakeMapping('cpt_card', 'sdc.haven.card'),
    ]);
    $this->assertSame(['cpt_hero', 'cpt_card'], array_keys($registry->all()));
  }

  public function testMissingForReportsUnmappedIds(): void {
    $registry = $this->makeRegistry([
      'cpt_hero' => $this->fakeMapping('cpt_hero', 'sdc.haven.hero'),
    ]);
    $missing = $registry->missingFor(['cpt_hero', 'cpt_card', 'cpt_footer']);
    $this->assertSame(['cpt_card', 'cpt_footer'], $missing);
  }

  public function testMissingForDeduplicatesInput(): void {
    $registry = $this->makeRegistry([]);
    $missing = $registry->missingFor(['cpt_card', 'cpt_card', 'cpt_footer']);
    $this->assertSame(['cpt_card', 'cpt_footer'], $missing);
  }

  public function testMissingForEmptyListReturnsEmpty(): void {
    $registry = $this->makeRegistry([
      'cpt_hero' => $this->fakeMapping('cpt_hero', 'sdc.haven.hero'),
    ]);
    $this->assertSame([], $registry->missingFor([]));
  }

  public function testMappingsWithEmptySourceIdAreSkipped(): void {
    // Defensive: a misconfigured mapping with empty source id mustn't
    // be returnable from the registry.
    $registry = $this->makeRegistry([
      'good' => $this->fakeMapping('good', 'sdc.x'),
      'bad' => $this->fakeMapping('', 'sdc.y'),
    ]);
    $this->assertCount(1, $registry->all());
    $this->assertNull($registry->findByCohesionComponentId(''));
  }

  /**
   * @param array<string, CohesionToCanvasMappingInterface> $mappings
   */
  private function makeRegistry(array $mappings): CohesionToCanvasMappingRegistry {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn(array_values($mappings));
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->with('cohesion_canvas_mapping')->willReturn($storage);
    return new CohesionToCanvasMappingRegistry($etm);
  }

  private function fakeMapping(string $cohesionId, string $canvasId): CohesionToCanvasMappingInterface {
    $m = $this->createMock(CohesionToCanvasMappingInterface::class);
    $m->method('getCohesionComponentId')->willReturn($cohesionId);
    $m->method('getCanvasComponentId')->willReturn($canvasId);
    return $m;
  }

}
