<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph_site_studio\Rehydrator\CohesionEntityReferenceRevisionsRehydrator;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Covers the Cohesion ERR rehydrator.
 *
 * Mirrors the EntityReferenceRevisionsRehydratorTest in
 * content_graph_paragraphs — same logic, different field-type ID.
 * Worth duplicating rather than cross-importing because the
 * paragraphs submodule may not be installed alongside this one.
 */
#[Group('content_graph_site_studio')]
final class CohesionEntityReferenceRevisionsRehydratorTest extends TestCase {

  /**
   * The entity matcher stub.
   */
  private EntityMatcherInterface $matcher;

  /**
   * The entity-type manager stub.
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * The rehydrator under test.
   */
  private CohesionEntityReferenceRevisionsRehydrator $rehydrator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->matcher = $this->createMock(EntityMatcherInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->rehydrator = new CohesionEntityReferenceRevisionsRehydrator(
      $this->matcher,
      $this->entityTypeManager,
    );
  }

  /**
   * Supports only the cohesion_entity_reference_revisions field type.
   */
  public function testSupportsOnlyCohesionFieldType(): void {
    $this->assertTrue($this->rehydrator->supportsFieldType('cohesion_entity_reference_revisions'));
    $this->assertFalse($this->rehydrator->supportsFieldType('entity_reference_revisions'), 'The Paragraphs ERR rehydrator owns that field type — this one stays separate.');
    $this->assertFalse($this->rehydrator->supportsFieldType('entity_reference'));
  }

  /**
   * Rehydrates a single cohesion_layout item to target id and revision.
   */
  public function testRehydratesSingleCohesionLayoutItem(): void {
    $target = $this->mockRevisionableLayout(id: 42, revisionId: 99);
    $this->matcher->method('match')
      ->with('cohesion_layout', 'layout-uuid-abc')
      ->willReturn($target);

    $result = $this->rehydrator->rehydrate('field_layout_canvas', [
      ['target_uuid' => 'layout-uuid-abc', 'target_entity_type' => 'cohesion_layout'],
    ]);

    $this->assertSame([], $result['warnings']);
    $this->assertSame([
      ['target_id' => 42, 'target_revision_id' => 99],
    ], $result['values']);
  }

  /**
   * Warns and drops an item that carries no target_uuid.
   */
  public function testMissingTargetUuidWarnsAndDrops(): void {
    $result = $this->rehydrator->rehydrate('field_layout_canvas', [
      ['target_entity_type' => 'cohesion_layout'],
    ]);
    $this->assertSame([], $result['values']);
    $this->assertNotEmpty($result['warnings']);
    $this->assertStringContainsString('no target_uuid', $result['warnings'][0]);
  }

  /**
   * Warns and drops an item whose target cannot be resolved.
   */
  public function testUnresolvableTargetWarnsAndDrops(): void {
    $this->matcher->method('match')->willReturn(NULL);
    $result = $this->rehydrator->rehydrate('field_layout_canvas', [
      ['target_uuid' => 'ghost', 'target_entity_type' => 'cohesion_layout'],
    ]);
    $this->assertSame([], $result['values']);
    $this->assertStringContainsString('could not be resolved', $result['warnings'][0]);
  }

  /**
   * Builds a mock revisionable entity carrying id + revision id.
   */
  private function mockRevisionableLayout(int $id, int $revisionId): RevisionableInterface {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(TRUE);
    $entity = $this->createMock(MockRevisionableLayout::class);
    $entity->method('id')->willReturn($id);
    $entity->method('getRevisionId')->willReturn($revisionId);
    $entity->method('getEntityType')->willReturn($entityType);
    return $entity;
  }

}

/**
 * Test seam for mocking a revisionable entity.
 *
 * PHPUnit cannot mock multiple interfaces directly, so we declare an
 * abstract class implementing both. createMock() against this then
 * satisfies both interfaces.
 */
abstract class MockRevisionableLayout implements EntityInterface, RevisionableInterface {
}
