<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Import\ImportLogInterface;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the import planner end-to-end against builder-produced packages.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportPlannerTest extends KernelTestBase {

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
   * A package whose contents match the target plans entirely as skip_identical.
   */
  public function testIdenticalPackagePlansAsSkip(): void {
    [$path] = $this->buildPackageForNewNode('skip identical');

    try {
      $plan = $this->container->get(ImportPlannerInterface::class)->plan($path);
      $this->assertTrue($plan->canApply(), 'Plan against an identical target must apply cleanly.');
      foreach ($plan->items as $item) {
        $this->assertSame(
          PlanItemStatus::SkipIdentical,
          $item->status,
          sprintf('Expected skip_identical for %s:%s, got %s', $item->entityType, $item->uuid, $item->status->value),
        );
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * A package whose root has been edited after export plans as create_revision.
   */
  public function testEditedTargetPlansAsCreateRevision(): void {
    [$path, $node] = $this->buildPackageForNewNode('original title');

    try {
      // Mutate the target after the package was built so the hashes diverge.
      $node->set('title', 'mutated after export');
      $node->save();
      $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

      $plan = $this->container->get(ImportPlannerInterface::class)->plan($path);
      $nodeItem = $this->findItem($plan->items, 'node', (string) $node->uuid());
      $this->assertNotNull($nodeItem);
      $this->assertSame(PlanItemStatus::CreateRevision, $nodeItem->status);
      $this->assertNotNull($nodeItem->packagedHash);
      $this->assertNotNull($nodeItem->targetHash);
      $this->assertNotSame($nodeItem->packagedHash, $nodeItem->targetHash);
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Packaging a node, deleting the target, then planning yields create.
   */
  public function testMissingTargetPlansAsCreate(): void {
    [$path, $node] = $this->buildPackageForNewNode('to be removed');

    try {
      $nodeUuid = (string) $node->uuid();
      // Wipe the target so the matcher can't resolve the UUID.
      $node->delete();

      $plan = $this->container->get(ImportPlannerInterface::class)->plan($path);
      $item = $this->findItem($plan->items, 'node', $nodeUuid);
      $this->assertNotNull($item);
      $this->assertSame(PlanItemStatus::Create, $item->status);
      $this->assertNull($item->targetHash);
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Target edited after a recorded import plans as conflict, not revision.
   */
  public function testTargetDivergedFromImportLogPlansAsConflict(): void {
    [$path, $node] = $this->buildPackageForNewNode('conflict baseline');

    try {
      // Record a prior import landing at the node's original hash.
      $row = $this->container->get('content_graph.database')->rows(
        'content_graph_entity',
        ['entity_type' => 'node', 'uuid' => $node->uuid()],
      );
      $originalHash = $row[0]['content_hash'];

      $this->container->get(ImportLogInterface::class)->record(
        entityType: 'node',
        uuid: (string) $node->uuid(),
        importedHash: $originalHash,
        packageUuid: 'prior-pkg-uuid',
        operatorUuid: NULL,
        status: 'create',
        importedAt: 1_700_000_000,
      );

      // Now edit the target so its hash diverges from BOTH the package
      // (built before the edit) and the last-imported hash (recorded
      // above). Package was built with title 'conflict baseline', so
      // editing the title leaves the package's hash equal to the
      // last-imported hash but the target's hash different.
      $node->set('title', 'edited locally');
      $node->save();
      $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

      $plan = $this->container->get(ImportPlannerInterface::class)->plan($path);
      $item = $this->findItem($plan->items, 'node', (string) $node->uuid());
      $this->assertNotNull($item);
      $this->assertSame(PlanItemStatus::Conflict, $item->status);
      $this->assertSame($originalHash, $item->detail['last_imported_hash'] ?? NULL);

      // The conflict has to say what diverged, not only that something
      // did. Without it, resolving one means opening two revisions and
      // comparing them by eye.
      $diff = $item->detail['diff'] ?? [];
      $this->assertNotSame([], $diff, 'A conflict must carry its field differences.');

      $titles = array_values(array_filter(
        $diff,
        static fn (array $entry): bool => ($entry['field'] ?? '') === 'title',
      ));
      $this->assertCount(1, $titles, 'The edited field is the one reported.');
      $this->assertStringContainsString('conflict baseline', (string) $titles[0]['packaged']);
      $this->assertStringContainsString('edited locally', (string) $titles[0]['target']);
      $this->assertTrue($titles[0]['affects_hash'], 'And it is one the hash covers.');
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Builds a small package and returns [path, root node].
   */
  private function buildPackageForNewNode(string $title): array {
    $author = User::create(['name' => 'planner author ' . bin2hex(random_bytes(4)), 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => $title,
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-plan-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
      outputPath: $output,
    );
    return [$output, $node];
  }

  /**
   * Finds a plan item matching the given entity type and UUID.
   *
   * @param list<\Drupal\content_graph\Import\ImportPlanItem> $items
   *   The plan items to search.
   * @param string $entityType
   *   The entity type ID to match.
   * @param string $uuid
   *   The entity UUID to match.
   *
   * @return \Drupal\content_graph\Import\ImportPlanItem|null
   *   The matching plan item, or NULL when none matches.
   */
  private function findItem(array $items, string $entityType, string $uuid): ?ImportPlanItem {
    foreach ($items as $item) {
      if ($item->entityType === $entityType && $item->uuid === $uuid) {
        return $item;
      }
    }
    return NULL;
  }

}
