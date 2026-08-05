<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\GraphIndexerInterface;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests how an unresolvable dependency is graded.
 *
 * Deleting something on the source and later promoting content that used
 * to reference it is the normal shape of this. Usually it resolves: the
 * planner asks the target, and if the target still holds the entity the
 * reference is fine. The interesting case is when it is gone from
 * everywhere.
 *
 * That used to block unconditionally, which meant content pointing at
 * something purged from every environment long ago could never be
 * promoted until somebody edited the dead reference out. But the
 * reference is already dangling on the source and Drupal tolerates it,
 * since a formatter skips an unresolvable target silently, so blocking
 * was stricter than Drupal itself.
 *
 * Required fields still block. There the reference is part of the
 * content's contract rather than incidental to it.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class MissingDependencySeverityTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'taxonomy',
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
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system', 'taxonomy']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
  }

  /**
   * An optional reference to a vanished entity reports without blocking.
   */
  public function testOptionalMissingDependencyDoesNotBlock(): void {
    $plan = $this->planNodeReferencingDeletedTerm(required: FALSE);
    $item = $this->itemWithStatus($plan, PlanItemStatus::MissingOptionalDependency);

    $this->assertNotNull($item, 'An optional dangling reference should be reported.');
    $this->assertFalse($item->status->isBlocking());
    $this->assertTrue($plan->canApply(), 'And the package should still be applicable.');
  }

  /**
   * A required reference to a vanished entity still blocks.
   */
  public function testRequiredMissingDependencyStillBlocks(): void {
    $plan = $this->planNodeReferencingDeletedTerm(required: TRUE);
    $item = $this->itemWithStatus($plan, PlanItemStatus::MissingDependency);

    $this->assertNotNull($item, 'A required dangling reference must block.');
    $this->assertTrue($item->status->isBlocking());
    $this->assertFalse($plan->canApply());
  }

  /**
   * The message says the target was deleted, not merely absent.
   *
   * The traversal already computed that distinction and the planner threw
   * it away, reporting only "absent from both package and target". It is
   * the difference between an operator hunting for a missing package and
   * one looking at an intentional deletion.
   */
  public function testReasonDistinguishesDeletedFromNeverSeen(): void {
    $plan = $this->planNodeReferencingDeletedTerm(required: TRUE);
    $item = $this->itemWithStatus($plan, PlanItemStatus::MissingDependency);

    $this->assertStringContainsString('deleted at the source', (string) $item->reason);
    $this->assertSame('deleted', $item->detail['reason'] ?? NULL);
  }

  /**
   * Builds a package for a node whose referenced term has been deleted.
   *
   * The term is deleted after the node is indexed, so the projection
   * still carries the edge while the target row is tombstoned, which is
   * exactly the state that reaches the traversal in practice.
   */
  private function planNodeReferencingDeletedTerm(bool $required): object {
    $fieldName = 'field_topic_' . ($required ? 'req' : 'opt');
    FieldStorageConfig::create([
      'field_name' => $fieldName,
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'field_name' => $fieldName,
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Topic',
      'required' => $required,
    ])->save();

    $term = Term::create(['vid' => 'tags', 'name' => 'doomed term']);
    $term->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'references a doomed term',
      'status' => 1,
      $fieldName => ['target_id' => $term->id()],
    ]);
    $node->save();

    // Gone from the source. The node keeps its dangling reference, which
    // is what Drupal does: nothing cleans up incoming references.
    //
    // The tombstone is written directly rather than by deleting alone,
    // because entity_delete only *queues* the projection update while
    // saves index immediately. Without draining that queue the row would
    // still read deleted = 0 and the traversal would resolve it happily.
    $termUuid = (string) $term->uuid();
    $term->delete();
    $this->container->get(GraphIndexerInterface::class)->deleteEntity('taxonomy_term', $termUuid);

    $package = tempnam(sys_get_temp_dir(), 'cg-missing-') . '.zip';
    if (file_exists($package)) {
      unlink($package);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]],
      outputPath: $package,
    );

    try {
      return $this->container->get(ImportPlannerInterface::class)->plan($package);
    } finally {
      if (file_exists($package)) {
        unlink($package);
      }
    }
  }

  /**
   * Helper: finds the first plan item carrying a status.
   */
  private function itemWithStatus(object $plan, PlanItemStatus $status): ?object {
    foreach ($plan->items as $item) {
      if ($item->status === $status) {
        return $item;
      }
    }
    return NULL;
  }

}
