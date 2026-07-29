<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_paragraphs\Unit\Rehydrator;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph_paragraphs\Rehydrator\EntityReferenceRevisionsRehydrator;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the entity_reference_revisions rehydrator.
 *
 * Mocks the EntityMatcher and the resolved target entities so the
 * test focuses on the rehydrator's translation logic: packaged
 * (target_uuid, target_revision_uuid) → runtime (target_id,
 * target_revision_id). No Drupal bootstrap.
 */
#[Group('content_graph_paragraphs')]
final class EntityReferenceRevisionsRehydratorTest extends TestCase {

  /**
   * The mocked entity matcher.
   *
   * @var \Drupal\content_graph\Import\EntityMatcherInterface
   */
  private EntityMatcherInterface $matcher;

  /**
   * The mocked entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * The rehydrator under test.
   *
   * @var \Drupal\content_graph_paragraphs\Rehydrator\EntityReferenceRevisionsRehydrator
   */
  private EntityReferenceRevisionsRehydrator $rehydrator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->matcher = $this->createMock(EntityMatcherInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->rehydrator = new EntityReferenceRevisionsRehydrator(
      $this->matcher,
      $this->entityTypeManager,
    );
  }

  /**
   * Tests that only the entity_reference_revisions field type is supported.
   */
  public function testSupportsOnlyEntityReferenceRevisionsFieldType(): void {
    $this->assertTrue($this->rehydrator->supportsFieldType('entity_reference_revisions'));
    $this->assertFalse($this->rehydrator->supportsFieldType('entity_reference'));
    $this->assertFalse($this->rehydrator->supportsFieldType('layout_section'));
    $this->assertFalse($this->rehydrator->supportsFieldType('text'));
  }

  /**
   * Tests resolving a single ERR item to local target and revision ids.
   *
   * Happy path: resolves a single ERR item to a local target_id plus the
   * latest local target_revision_id.
   */
  public function testRehydratesSingleItemWithLatestRevision(): void {
    $target = $this->mockRevisionableParagraph(id: 42, revisionId: 99);
    $this->matcher->method('match')
      ->with('paragraph', 'para-uuid-abc')
      ->willReturn($target);

    $result = $this->rehydrator->rehydrate('field_paragraphs', [
      ['target_uuid' => 'para-uuid-abc', 'target_entity_type' => 'paragraph'],
    ]);

    $this->assertSame([], $result['warnings']);
    $this->assertSame([
      ['target_id' => 42, 'target_revision_id' => 99],
    ], $result['values']);
  }

  /**
   * Tests that multiple items rehydrate in order, preserving delta sequence.
   */
  public function testRehydratesMultipleItemsInOrder(): void {
    $first = $this->mockRevisionableParagraph(id: 1, revisionId: 11);
    $second = $this->mockRevisionableParagraph(id: 2, revisionId: 22);
    $this->matcher->method('match')
      ->willReturnCallback(static fn (string $type, string $uuid) => match ($uuid) {
        'p-1' => $first,
        'p-2' => $second,
        default => NULL,
      });

    $result = $this->rehydrator->rehydrate('field_paragraphs', [
      ['target_uuid' => 'p-1', 'target_entity_type' => 'paragraph'],
      ['target_uuid' => 'p-2', 'target_entity_type' => 'paragraph'],
    ]);

    $this->assertSame([
      ['target_id' => 1, 'target_revision_id' => 11],
      ['target_id' => 2, 'target_revision_id' => 22],
    ], $result['values']);
  }

  /**
   * Tests that a missing target_uuid drops the item with a named warning.
   *
   * Missing target_uuid is a malformed package; the item is dropped with a
   * named warning so the operator can find which field and delta.
   */
  public function testMissingTargetUuidDropsItemWithWarning(): void {
    $result = $this->rehydrator->rehydrate('field_paragraphs', [
      ['target_entity_type' => 'paragraph'],
    ]);

    $this->assertSame([], $result['values']);
    $this->assertCount(1, $result['warnings']);
    $this->assertStringContainsString('field_paragraphs delta 0', $result['warnings'][0]);
    $this->assertStringContainsString('no target_uuid', $result['warnings'][0]);
  }

  /**
   * Tests that an unresolvable target drops the item with a warning.
   *
   * An unresolved target (matcher returns NULL) drops the item with a
   * specific warning. The most common cause is the paragraph not being
   * part of the package; referencing a paragraph that doesn't exist is
   * worse than dropping the reference.
   */
  public function testUnresolvableTargetDropsItemWithWarning(): void {
    $this->matcher->method('match')->willReturn(NULL);

    $result = $this->rehydrator->rehydrate('field_paragraphs', [
      ['target_uuid' => 'ghost-uuid', 'target_entity_type' => 'paragraph'],
    ]);

    $this->assertSame([], $result['values']);
    $this->assertCount(1, $result['warnings']);
    $this->assertStringContainsString('paragraph:ghost-uuid', $result['warnings'][0]);
    $this->assertStringContainsString('could not be resolved', $result['warnings'][0]);
  }

  /**
   * Tests that a non-revisionable target omits the revision id.
   *
   * A non-revisionable target uses target_id only, with no
   * target_revision_id in the rehydrated value.
   */
  public function testNonRevisionableTargetOmitsRevisionId(): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->method('id')->willReturn(7);
    $this->matcher->method('match')->willReturn($entity);

    $result = $this->rehydrator->rehydrate('field_some_ref_revisions', [
      ['target_uuid' => 'whatever', 'target_entity_type' => 'paragraph'],
    ]);

    $this->assertSame([
      ['target_id' => 7],
    ], $result['values']);
    $this->assertSame([], $result['warnings']);
  }

  /**
   * Tests that mixed resolved and missing items produce a partial result.
   *
   * One resolved item and one missing: the resolved item lands and the
   * missing one warns. This is a common shape on partial imports.
   */
  public function testMixedResolvedAndMissingItemsArePartialResult(): void {
    $resolved = $this->mockRevisionableParagraph(id: 5, revisionId: 55);
    $this->matcher->method('match')
      ->willReturnCallback(static fn (string $type, string $uuid) => match ($uuid) {
        'good' => $resolved,
        default => NULL,
      });

    $result = $this->rehydrator->rehydrate('field_paragraphs', [
      ['target_uuid' => 'good', 'target_entity_type' => 'paragraph'],
      ['target_uuid' => 'missing', 'target_entity_type' => 'paragraph'],
    ]);

    $this->assertSame([
      ['target_id' => 5, 'target_revision_id' => 55],
    ], $result['values']);
    $this->assertCount(1, $result['warnings']);
    $this->assertStringContainsString('paragraph:missing', $result['warnings'][0]);
  }

  /**
   * Builds a mock revisionable entity with the given id and revision id.
   *
   * Used by tests that need the rehydrator to read those back via the
   * matcher's return value.
   *
   * @param int $id
   *   The entity id the mock should return.
   * @param int $revisionId
   *   The revision id the mock should return.
   *
   * @return \Drupal\Core\Entity\RevisionableInterface
   *   The configured mock entity.
   */
  private function mockRevisionableParagraph(int $id, int $revisionId): RevisionableInterface {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(TRUE);

    $entity = $this->createMock(MockRevisionableParagraph::class);
    $entity->method('id')->willReturn($id);
    $entity->method('getRevisionId')->willReturn($revisionId);
    $entity->method('getEntityType')->willReturn($entityType);
    return $entity;
  }

}

/**
 * Test seam that mixes the two interfaces the rehydrator needs.
 *
 * The matcher returns ?EntityInterface so we need an entity that's
 * BOTH EntityInterface AND RevisionableInterface. PHPUnit can't
 * mock multiple interfaces directly; this dummy class declares the
 * union so createMock() works.
 */
abstract class MockRevisionableParagraph implements EntityInterface, RevisionableInterface {

}
