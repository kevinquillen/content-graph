<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Layout Builder provider against a real layout structure.
 *
 * @group content_graph
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class LayoutBuilderProviderTest extends KernelTestBase {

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
    $this->installConfig(['filter', 'system']);

    NodeType::create(['type' => 'landing', 'name' => 'Landing'])->save();
    BlockContentType::create(['id' => 'hero', 'label' => 'Hero'])->save();
    BlockContentType::create(['id' => 'cta', 'label' => 'CTA'])->save();
  }

  /**
   * The provider claims entities with a layout_section field.
   */
  public function testProviderClaimsLayoutBuilderEntities(): void {
    $node = $this->createLayoutNode();
    $manager = $this->container->get(ContentGraphProviderManagerInterface::class);
    $provider = $manager->getProviderForEntity($node);

    $this->assertNotNull($provider);
    $this->assertSame('layout_builder', $provider->getPluginId());
  }

  /**
   * Inline blocks emit edges keyed by the resolved block_content UUID.
   */
  public function testInlineBlocksProduceEdgesToBlockContent(): void {
    $hero = $this->createInlineBlock('hero', 'Inline hero');
    $cta = $this->createInlineBlock('cta', 'Inline CTA');
    $node = $this->createLayoutNode([
      $this->buildSection('layout_onecol', [
        $this->buildInlineBlockComponent('aaa-1', $hero, 'content'),
        $this->buildInlineBlockComponent('aaa-2', $cta, 'content'),
      ]),
    ]);

    $provider = $this->container->get(ContentGraphProviderManagerInterface::class)
      ->getProviderForEntity($node);
    $edges = $provider->discoverEdges($node);

    $layoutEdges = array_values(array_filter(
      $edges,
      static fn (array $e): bool => $e['edge_kind'] === 'layout_inline_block',
    ));
    $this->assertCount(2, $layoutEdges, 'One edge per inline block component.');

    $targetUuids = array_map(static fn (array $e): string => (string) $e['target_uuid'], $layoutEdges);
    sort($targetUuids);
    $expected = [(string) $hero->uuid(), (string) $cta->uuid()];
    sort($expected);
    $this->assertSame($expected, $targetUuids);
  }

  /**
   * Reusable block_content:UUID components produce an edge by UUID.
   */
  public function testReusableBlockContentComponentsProduceEdges(): void {
    $reusable = $this->createInlineBlock('hero', 'Reusable hero', reusable: TRUE);
    $node = $this->createLayoutNode([
      $this->buildSection('layout_onecol', [
        new SectionComponent('bbb-1', 'content', [
          'id' => 'block_content:' . $reusable->uuid(),
          'label' => 'Reusable',
          'provider' => 'block_content',
        ]),
      ]),
    ]);

    $provider = $this->container->get(ContentGraphProviderManagerInterface::class)
      ->getProviderForEntity($node);
    $edges = $provider->discoverEdges($node);

    $reusableEdges = array_values(array_filter(
      $edges,
      static fn (array $e): bool => $e['edge_kind'] === 'layout_block_content',
    ));
    $this->assertCount(1, $reusableEdges);
    $this->assertSame((string) $reusable->uuid(), (string) $reusableEdges[0]['target_uuid']);
  }

  /**
   * The hash input includes layout structure so edits invalidate it.
   */
  public function testNormalizeOutputChangesWhenLayoutChanges(): void {
    $hero = $this->createInlineBlock('hero', 'Hero');
    $sectionA = $this->buildSection('layout_onecol', [
      $this->buildInlineBlockComponent('uid-1', $hero, 'content'),
    ]);
    $node = $this->createLayoutNode([$sectionA]);

    $provider = $this->container->get(ContentGraphProviderManagerInterface::class)
      ->getProviderForEntity($node);
    $first = $provider->normalize($node);

    // Mutate the section's layout settings; rerun normalize.
    $sectionB = $this->buildSection('layout_onecol', [
      $this->buildInlineBlockComponent('uid-1', $hero, 'header'),
    ]);
    $node->set('layout_builder__layout', [['section' => $sectionB]]);
    $second = $provider->normalize($node);

    $this->assertNotSame(json_encode($first), json_encode($second));
  }

  /**
   * Portable serialization replaces local block_id with block_uuid.
   */
  public function testSerializeForPackageReplacesBlockIdWithBlockUuid(): void {
    $hero = $this->createInlineBlock('hero', 'Hero');
    $node = $this->createLayoutNode([
      $this->buildSection('layout_onecol', [
        $this->buildInlineBlockComponent('uid-1', $hero, 'content'),
      ]),
    ]);

    // The provider's serializeForPackage wraps the default serializer
    // and overrides the layout field — fetch it via the provider so we
    // exercise the wired plugin.
    $provider = $this->container->get(ContentGraphProviderManagerInterface::class)
      ->getProviderForEntity($node);
    $payload = $provider->serializeForPackage($node);

    $this->assertSame('layout_section', $payload['fields']['layout_builder__layout']['type']);
    $sections = $payload['fields']['layout_builder__layout']['values'];
    $this->assertCount(1, $sections);
    $component = $sections[0]['components'][0];
    $this->assertSame('uid-1', $component['uuid']);
    $this->assertSame('inline_block:hero', $component['plugin_id']);
    $this->assertSame((string) $hero->uuid(), $component['configuration']['block_uuid']);
    $this->assertArrayNotHasKey('block_id', $component['configuration']);
    $this->assertArrayNotHasKey('block_revision_id', $component['configuration']);
    $this->assertArrayNotHasKey('block_serialized', $component['configuration']);
  }

  /**
   * Builds a node with a populated layout_builder__layout field.
   *
   * Uses the given sections, or one empty section by default.
   */
  private function createLayoutNode(?array $sections = NULL): Node {
    $this->ensureLayoutField();
    $author = User::create(['name' => 'lb author ' . bin2hex(random_bytes(3)), 'status' => 1]);
    $author->save();

    $values = [
      'type' => 'landing',
      'title' => 'lb test node',
      'uid' => $author->id(),
      'status' => 1,
    ];
    if ($sections !== NULL) {
      $values['layout_builder__layout'] = array_map(
        static fn (Section $section): array => ['section' => $section],
        $sections,
      );
    }
    $node = Node::create($values);
    $node->save();
    return $node;
  }

  /**
   * Creates and attaches the layout_builder__layout field on demand.
   */
  private function ensureLayoutField(): void {
    $entity_definition_update_manager = \Drupal::entityDefinitionUpdateManager();
    $storage = $entity_definition_update_manager->getFieldStorageDefinition('layout_builder__layout', 'node');
    if ($storage !== NULL) {
      return;
    }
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

  /**
   * Builds a Section value object from the given components.
   *
   * @param string $layoutId
   *   The layout plugin id.
   * @param list<\Drupal\layout_builder\SectionComponent> $components
   *   The components to place in the section.
   */
  private function buildSection(string $layoutId, array $components): Section {
    return new Section(
      $layoutId,
      [],
      array_combine(
        array_map(static fn (SectionComponent $c): string => $c->getUuid(), $components),
        $components,
      ),
    );
  }

  /**
   * Helper: builds an inline_block SectionComponent referencing a block.
   */
  private function buildInlineBlockComponent(string $uuid, BlockContent $block, string $region): SectionComponent {
    return new SectionComponent($uuid, $region, [
      'id' => 'inline_block:' . $block->bundle(),
      'label' => $block->label(),
      'provider' => 'layout_builder',
      'block_id' => (int) $block->id(),
      'block_revision_id' => (int) $block->getRevisionId(),
    ]);
  }

  /**
   * Helper: creates a block_content entity for use as a component target.
   */
  private function createInlineBlock(string $bundle, string $label, bool $reusable = FALSE): BlockContent {
    $block = BlockContent::create([
      'type' => $bundle,
      'info' => $label,
      'reusable' => $reusable,
    ]);
    $block->save();
    return $block;
  }

}
