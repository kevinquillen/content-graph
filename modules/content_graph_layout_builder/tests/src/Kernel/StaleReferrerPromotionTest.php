<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\content_graph\Import\ImportPlan;
use Drupal\content_graph\Import\ImportPlanItem;

/**
 * Tests promoting entities whose pinned reference would go stale.
 *
 * The applier cuts a new revision for every entity it updates. Anything
 * pinning a specific revision of that entity has to be rewritten too, or it
 * keeps pointing at the revision the target held beforehand and renders the
 * superseded content. The referrer's own hash does not move when only its
 * child changed, so it plans as skip_identical and is never written.
 *
 * Layout Builder drives these tests because it pins revisions exactly as
 * entity_reference_revisions does: components store `block_revision_id`,
 * and InlineBlock::getEntity() resolves it with loadRevision(). The
 * behavior was first confirmed on real nested paragraphs, where updating a
 * child with setNewRevision(TRUE) moved its default revision while the
 * parent's target_revision_id stayed put.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class StaleReferrerPromotionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'block_content',
    'content_graph',
    'content_graph_layout_builder',
    'field',
    'filter',
    'layout_builder',
    'layout_discovery',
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
    $this->installEntitySchema('block_content');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('layout_builder', ['inline_block_usage']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['filter', 'system']);

    NodeType::create(['type' => 'landing', 'name' => 'Landing'])->save();
    BlockContentType::create(['id' => 'hero', 'label' => 'Hero'])->save();
    $this->ensureLayoutField();
  }

  /**
   * A node pinning a changed block is promoted off skip_identical.
   */
  public function testReferrerOfChangedEntityIsPromoted(): void {
    [$node, $block, $package] = $this->buildFixture();

    try {
      // The target's copy of the block diverges from the packaged one,
      // which is what an editor changing only the block looks like. The
      // node itself is untouched, so its hash still matches the package:
      // references are fingerprinted by target UUID, which has not moved.
      $block->set('info', 'Hero block, edited on the target');
      $block->setNewRevision(TRUE);
      $block->save();
      $this->container->get('content_graph.live_indexer')->indexDependencyClosure($block);

      $plan = $this->container->get(ImportPlannerInterface::class)->plan($package);
      $statuses = $this->statusesByUuid($plan);

      $this->assertSame(
        PlanItemStatus::CreateRevision,
        $statuses['block_content:' . $block->uuid()],
        'The changed block itself must be rewritten.',
      );
      $this->assertSame(
        PlanItemStatus::CreateRevision,
        $statuses['node:' . $node->uuid()],
        'The node pins the block revision, so it must be rewritten rather than skipped.',
      );

      $reason = $this->itemFor($plan, 'node', (string) $node->uuid())->reason ?? '';
      $this->assertStringContainsString('pins a revision', strtolower($reason));
    } finally {
      $this->cleanUp($package);
    }
  }

  /**
   * With nothing changed, no referrer is promoted.
   *
   * Guards against the pass firing on every import and rewriting the whole
   * graph, which would defeat skip_identical entirely.
   */
  public function testUnchangedPackagePromotesNothing(): void {
    [$node, $block, $package] = $this->buildFixture();

    try {
      $plan = $this->container->get(ImportPlannerInterface::class)->plan($package);
      $statuses = $this->statusesByUuid($plan);

      $this->assertSame(
        PlanItemStatus::SkipIdentical,
        $statuses['block_content:' . $block->uuid()],
        'An unchanged block must still be skipped.',
      );
      $this->assertSame(
        PlanItemStatus::SkipIdentical,
        $statuses['node:' . $node->uuid()],
        'An unchanged node must not be promoted when nothing it pins changed.',
      );
    } finally {
      $this->cleanUp($package);
    }
  }

  /**
   * A plain entity_reference must not promote its referrer.
   *
   * The node references its author through `uid`, which stores only a
   * target_id and always renders whatever the default revision is, so it
   * never goes stale and its referrer never needs rewriting. Widening the
   * pinning list to ordinary references would rewrite half the graph on
   * every import, so this is the guard against that.
   */
  public function testPlainReferenceDoesNotPromoteItsReferrer(): void {
    [$node, $block, $package] = $this->buildFixture();
    $author = $node->getOwner();

    try {
      // Diverge the author on the target, leaving the node and block alone.
      $author->set('name', 'promotion author renamed');
      $author->save();
      $this->container->get('content_graph.live_indexer')->indexDependencyClosure($author);

      $plan = $this->container->get(ImportPlannerInterface::class)->plan($package);
      $statuses = $this->statusesByUuid($plan);

      $this->assertSame(
        PlanItemStatus::CreateRevision,
        $statuses['user:' . $author->uuid()],
        'The changed author must be rewritten.',
      );
      $this->assertSame(
        PlanItemStatus::SkipIdentical,
        $statuses['node:' . $node->uuid()],
        'A plain entity_reference does not pin a revision, so the node must stay skipped.',
      );
      $this->assertSame(
        PlanItemStatus::SkipIdentical,
        $statuses['block_content:' . $block->uuid()],
        'The untouched block must stay skipped.',
      );
    } finally {
      $this->cleanUp($package);
    }
  }

  /**
   * Helper: node with one inline block, indexed, packaged.
   *
   * @return array{0: \Drupal\node\Entity\Node, 1: \Drupal\block_content\Entity\BlockContent, 2: string}
   *   The node, the block, and the package path.
   */
  private function buildFixture(): array {
    $author = User::create(['name' => 'promotion author', 'status' => 1]);
    $author->save();

    $block = BlockContent::create([
      'type' => 'hero',
      'info' => 'Hero block',
      'reusable' => FALSE,
    ]);
    $block->save();

    $section = new Section('layout_onecol', [], [
      'comp-1' => new SectionComponent('comp-1', 'content', [
        'id' => 'inline_block:hero',
        'label' => 'Hero',
        'provider' => 'layout_builder',
        'view_mode' => 'full',
        'block_id' => (int) $block->id(),
        'block_revision_id' => (int) $block->getRevisionId(),
      ]),
    ]);
    $node = Node::create([
      'type' => 'landing',
      'title' => 'promotion node',
      'uid' => $author->id(),
      'status' => 1,
      'layout_builder__layout' => [['section' => $section]],
    ]);
    $node->save();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-promote-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => (string) $node->uuid()]],
      outputPath: $output,
    );

    return [$node, $block, $output];
  }

  /**
   * Helper: maps "entity_type:uuid" to plan status.
   *
   * @return array<string, \Drupal\content_graph\Import\PlanItemStatus>
   *   Statuses keyed by entity key.
   */
  private function statusesByUuid($plan): array {
    $out = [];
    foreach ($plan->items as $item) {
      $out[$item->entityType . ':' . $item->uuid] = $item->status;
    }
    return $out;
  }

  /**
   * Helper: returns one plan item by entity type and UUID.
   */
  private function itemFor(ImportPlan $plan, string $entityType, string $uuid): ImportPlanItem {
    foreach ($plan->items as $item) {
      if ($item->entityType === $entityType && $item->uuid === $uuid) {
        return $item;
      }
    }
    $this->fail(sprintf('No plan item for %s:%s', $entityType, $uuid));
  }

  /**
   * Helper: removes a generated package.
   */
  private function cleanUp(string $package): void {
    if (file_exists($package)) {
      unlink($package);
    }
  }

  /**
   * Creates the layout_builder__layout field on the landing bundle.
   */
  private function ensureLayoutField(): void {
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'layout_builder__layout',
      'type' => 'layout_section',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'landing',
      'field_name' => 'layout_builder__layout',
      'label' => 'Layout',
    ])->save();
  }

}
