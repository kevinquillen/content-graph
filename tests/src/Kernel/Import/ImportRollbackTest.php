<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\EntityApplierInterface;
use Drupal\content_graph\Import\EntityApplierResult;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies the orchestrator rolls back DB writes when an item fails.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportRollbackTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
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
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * A failure mid-apply rolls back every entity that already wrote.
   */
  public function testFailureRollsBackEarlierEntities(): void {
    $author = User::create(['name' => 'rollback author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'rollback target', 'uid' => $author->id(), 'status' => 1]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-rb-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
        outputPath: $output,
      );
      $nodeUuid = (string) $node->uuid();
      $authorUuid = (string) $author->uuid();
      $node->delete();
      $author->delete();

      // Swap in an applier that fails on the node so the user applies
      // first, the node fails, and we can verify the user disappears
      // again after rollback.
      $this->container->set(
        EntityApplierInterface::class,
        new FailingEntityApplier(
          decorated: $this->container->get('content_graph.import.entity_applier'),
          failOnEntityType: 'node',
        ),
      );
      $this->container->set('content_graph.import.entity_applier', $this->container->get(EntityApplierInterface::class));
      // Rebuild the applier service so it picks up the failing dependency.
      $this->container->set(ImportApplierInterface::class, NULL);
      $this->container->set('content_graph.import.applier', NULL);
      $report = $this->container->get(ImportApplierInterface::class)->apply($output);

      $this->assertFalse($report->completed, 'Apply should fail when the swapped applier rejects the node.');
      $this->assertTrue($report->rolledBack, 'Failure with rollback enabled must record the rollback.');

      // User was successfully created mid-apply, then the failure on the
      // node triggered rollback. Both should now be absent on the target.
      $userMatches = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['uuid' => $authorUuid]);
      $nodeMatches = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['uuid' => $nodeUuid]);
      $this->assertEmpty($userMatches, 'Rollback must undo the user that applied before the failing node.');
      $this->assertEmpty($nodeMatches, 'The node never persisted, so it must remain absent.');

      // Import log entries written before the failure must also have
      // rolled back, otherwise a re-run would skip-identical against a
      // ghost state.
      $logRows = $this->container->get('content_graph.database')->rows('content_graph_import_log');
      $this->assertSame([], $logRows, 'Import log writes must roll back alongside entity writes.');
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

}

/**
 * Test double: forwards apply() except for a chosen entity type, which fails.
 */
final readonly class FailingEntityApplier implements EntityApplierInterface {

  public function __construct(
    private EntityApplierInterface $decorated,
    private string $failOnEntityType,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function apply(ImportPlanItem $item, array $payload, ?EntityInterface $existing): EntityApplierResult {
    if ($item->entityType === $this->failOnEntityType) {
      return EntityApplierResult::failure('Forced failure for rollback test.');
    }
    return $this->decorated->apply($item, $payload, $existing);
  }

}
