<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\GraphIndexerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Core\Routing\RouteMatch;
use Drupal\node\Entity\NodeType;
use Symfony\Component\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests excluding entity types and bundles from the graph.
 *
 * The gate lives in GraphIndexerInterface::supports() because every path
 * into the projection funnels through it: the save hooks, the queue worker,
 * the live indexer and the rebuild command. One gate means a type cannot be
 * excluded from editing yet still arrive via a backfill.
 *
 * Nothing is excluded by default. Switching a type off also removes it from
 * other entities' dependency closures, so it stops being carried inside
 * their packages, which is the intent for derived data such as path aliases
 * and a mistake for anything an editor authors.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphScopeSettingsTest extends KernelTestBase {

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
    $this->installConfig(['field', 'filter', 'node', 'system', 'content_graph']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
  }

  /**
   * Everything is graphed when nothing is configured.
   *
   * Guards the default, since a mistake here would silently shrink every
   * package on every site that has not touched the setting.
   */
  public function testEverythingIsGraphedByDefault(): void {
    $node = $this->createNode('article', 'default scope');

    $this->assertTrue(
      $this->container->get(GraphIndexerInterface::class)->supports($node),
      'With no configuration, an ordinary content entity must be graphed.',
    );
    $this->assertSame(1, $this->indexRows($node), 'Saving it must index it.');
  }

  /**
   * An excluded entity type is not indexed at all.
   */
  public function testExcludedEntityTypeIsNotIndexed(): void {
    $this->config('content_graph.settings')
      ->set('disabled_entity_types', ['node'])
      ->save();

    $node = $this->createNode('article', 'excluded type');

    $this->assertFalse(
      $this->container->get(GraphIndexerInterface::class)->supports($node),
      'An excluded entity type must not be supported.',
    );
    $this->assertSame(0, $this->indexRows($node), 'An excluded entity type must leave no projection row.');
  }

  /**
   * An excluded bundle is skipped while its siblings are still graphed.
   */
  public function testExcludedBundleIsSkippedButSiblingsAreNot(): void {
    $this->config('content_graph.settings')
      ->set('disabled_bundles', ['node' => ['page']])
      ->save();

    $excluded = $this->createNode('page', 'excluded bundle');
    $kept = $this->createNode('article', 'kept bundle');

    $this->assertSame(0, $this->indexRows($excluded), 'The excluded bundle must not be indexed.');
    $this->assertSame(1, $this->indexRows($kept), 'A sibling bundle must still be indexed.');
  }

  /**
   * Excluding one entity type does not affect another.
   */
  public function testExclusionIsScopedToItsEntityType(): void {
    $this->config('content_graph.settings')
      ->set('disabled_entity_types', ['user'])
      ->save();

    $node = $this->createNode('article', 'unaffected');

    $this->assertSame(1, $this->indexRows($node), 'Excluding users must not stop nodes being graphed.');
  }

  /**
   * The per-entity graph tabs are hidden for anything not graphed.
   *
   * The Content graph and Content JSON tabs are registered for every
   * content entity type with a canonical link, which predates there being
   * any way to scope the graph. Left ungated they advertise a projection
   * row that does not exist. Drupal hides a local task whose route denies
   * access, so gating the route is what removes the tab.
   */
  public function testEntityTabsAreGatedByTheSameConfiguration(): void {
    $node = $this->createNode('article', 'tab gating');
    $route = new Route('/node/{node}/content-graph', ['entity_type_id' => 'node']);
    $match = new RouteMatch('entity.node.content_graph', $route, ['node' => $node], ['node' => $node->id()]);
    $check = $this->container->get('content_graph.access.graphed_entity');

    $this->assertTrue($check->access($route, $match)->isAllowed(), 'Graphed content must keep its tabs.');

    $this->config('content_graph.settings')->set('disabled_entity_types', ['node'])->save();
    $this->assertFalse($check->access($route, $match)->isAllowed(), 'An excluded entity type must lose its tabs.');

    $this->config('content_graph.settings')
      ->set('disabled_entity_types', [])
      ->set('disabled_bundles', ['node' => ['article']])
      ->save();
    $this->assertFalse($check->access($route, $match)->isAllowed(), 'An excluded bundle must lose its tabs.');

    $this->config('content_graph.settings')->set('disabled_bundles', ['node' => ['page']])->save();
    $this->assertTrue($check->access($route, $match)->isAllowed(), 'Excluding a sibling bundle must not affect this one.');
  }

  /**
   * Helper: creates and saves a node.
   */
  private function createNode(string $bundle, string $title): Node {
    $node = Node::create(['type' => $bundle, 'title' => $title, 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * Helper: counts projection rows for a node.
   */
  private function indexRows(Node $node): int {
    return (int) $this->container->get('database')->select('content_graph_entity', 'e')
      ->condition('entity_type', 'node')
      ->condition('uuid', (string) $node->uuid())
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
