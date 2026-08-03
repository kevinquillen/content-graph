<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Plugin\ContentGraphProvider;

use Drupal\content_graph\ContentGraphProviderManagerInterface;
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
 * Kernel coverage for link fields that name an entity.
 *
 * A link field stores one of several URI forms. `entity:node/12` was
 * already followed. `internal:/node/12` was not, so an editor who picked a
 * target through a path rather than an autocomplete reference produced no
 * edge at all: the link was absent from the closure, so promotion omitted
 * the target and an orphan audit counted it unreferenced.
 *
 * The path is resolved through the router rather than parsed. Parsing by
 * hand looks adequate against `/node/12` and breaks on `/taxonomy/term/5`,
 * where the first segment is not the entity type, which is why the
 * taxonomy case is covered here explicitly.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class DefaultEntityProviderLinkEdgeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'link',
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
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_related_link',
      'entity_type' => 'node',
      'type' => 'link',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_related_link',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Related link',
    ])->save();

    // Resolving an internal path needs a populated router table, which a
    // kernel test does not build on its own.
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * An `internal:` path to a node produces an edge.
   *
   * This is the regression the fix was for.
   */
  public function testInternalPathToNodeProducesAnEdge(): void {
    $target = $this->createNode('link target');
    $source = $this->createNodeLinkingTo('internal:/node/' . $target->id());

    $edge = $this->soleLinkEdge($source);
    $this->assertSame('node', $edge['target_entity_type']);
    $this->assertSame((string) $target->id(), $edge['target_id']);
    $this->assertSame((string) $target->uuid(), $edge['target_uuid']);
    $this->assertSame('field_related_link', $edge['field_name']);
    $this->assertSame('link', $edge['field_type']);
  }

  /**
   * An `internal:` path to a taxonomy term resolves to the right type.
   *
   * The case that rules out parsing the path by hand: the first segment of
   * `/taxonomy/term/5` is `taxonomy`, which is not an entity type, so only
   * asking the router gives the correct answer.
   */
  public function testInternalPathToTaxonomyTermResolvesToTheTermType(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'linked term']);
    $term->save();
    $source = $this->createNodeLinkingTo('internal:/taxonomy/term/' . $term->id());

    $edge = $this->soleLinkEdge($source);
    $this->assertSame('taxonomy_term', $edge['target_entity_type']);
    $this->assertSame((string) $term->id(), $edge['target_id']);
    $this->assertSame((string) $term->uuid(), $edge['target_uuid']);
  }

  /**
   * The pre-existing `entity:` form keeps working unchanged.
   */
  public function testEntityUriStillProducesAnEdge(): void {
    $target = $this->createNode('entity uri target');
    $source = $this->createNodeLinkingTo('entity:node/' . $target->id());

    $edge = $this->soleLinkEdge($source);
    $this->assertSame('node', $edge['target_entity_type']);
    $this->assertSame((string) $target->uuid(), $edge['target_uuid']);
  }

  /**
   * An external URL is not a dependency.
   */
  public function testExternalUrlProducesNoEdge(): void {
    $source = $this->createNodeLinkingTo('https://example.com/somewhere');
    $this->assertSame([], $this->linkEdges($source));
  }

  /**
   * A path the router cannot match produces no edge.
   *
   * Covers both a route that does not exist and a link to a since-deleted
   * node, which the router refuses to convert. An unresolvable path is not
   * a dependency anything can act on, so emitting no edge is correct
   * rather than a silent miss.
   */
  public function testUnresolvablePathProducesNoEdge(): void {
    $this->assertSame([], $this->linkEdges($this->createNodeLinkingTo('internal:/no/such/path')));
    $this->assertSame([], $this->linkEdges($this->createNodeLinkingTo('internal:/node/999999')));
  }

  /**
   * A link to the front page names no entity.
   */
  public function testFrontPageLinkProducesNoEdge(): void {
    $this->assertSame([], $this->linkEdges($this->createNodeLinkingTo('internal:/')));
  }

  /**
   * Helper: creates a plain node.
   */
  private function createNode(string $title): Node {
    $node = Node::create(['type' => 'article', 'title' => $title, 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * Helper: creates a node whose link field holds the given URI.
   */
  private function createNodeLinkingTo(string $uri): Node {
    $node = Node::create([
      'type' => 'article',
      'title' => 'source for ' . $uri,
      'status' => 1,
      'field_related_link' => ['uri' => $uri],
    ]);
    $node->save();
    return $node;
  }

  /**
   * Helper: returns the link edges discovered for a node.
   *
   * @return list<array>
   *   Edges whose kind is `link`.
   */
  private function linkEdges(Node $node): array {
    $provider = $this->container
      ->get(ContentGraphProviderManagerInterface::class)
      ->getProviderForEntity($node);
    $this->assertNotNull($provider, 'A provider must claim node entities.');
    return array_values(array_filter(
      $provider->discoverEdges($node),
      static fn (array $e): bool => ($e['edge_kind'] ?? '') === 'link',
    ));
  }

  /**
   * Helper: asserts exactly one link edge and returns it.
   *
   * @return array
   *   The single discovered link edge.
   */
  private function soleLinkEdge(Node $node): array {
    $edges = $this->linkEdges($node);
    $this->assertCount(1, $edges, 'Exactly one link edge was expected.');
    return $edges[0];
  }

}
