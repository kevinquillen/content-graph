<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_layout_builder\Kernel\Rehydrator;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph_layout_builder\Rehydrator\LayoutSectionRehydrator;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel integration tests for LayoutSectionRehydrator.
 *
 * Catches integration bugs that mock-based unit tests miss — e.g.,
 * Drupal's layout_section field setter quietly rejecting a malformed
 * Section, or BlockContent's revision-id surface not behaving like
 * the test stubs assumed.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class LayoutSectionRehydratorKernelTest extends KernelTestBase {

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
    $this->ensureLayoutField();
  }

  /**
   * Inline_block components resolve block_uuid against real storage.
   *
   * The rehydrator maps block_uuid to the real block_content entity's id and
   * revision_id at rehydrate time.
   */
  public function testInlineBlockResolvesAgainstRealStorage(): void {
    $block = $this->createBlock('Inline hero');
    $matcher = $this->container->get(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      [
        'layout_id' => 'layout_onecol',
        'layout_settings' => [],
        'components' => [
          [
            'uuid' => 'comp-1',
            'plugin_id' => 'inline_block:hero',
            'region' => 'content',
            'weight' => 0,
            'configuration' => [
              'id' => 'inline_block:hero',
              'provider' => 'layout_builder',
              'block_uuid' => (string) $block->uuid(),
            ],
          ],
        ],
      ],
    ]);

    $this->assertSame([], $result['warnings']);
    $component = $result['values'][0]['section']->getComponents()['comp-1'];
    $config = $component->get('configuration');
    $this->assertSame((int) $block->id(), $config['block_id']);
    $this->assertSame((int) $block->getRevisionId(), $config['block_revision_id']);
    $this->assertArrayNotHasKey('block_uuid', $config);
  }

  /**
   * Rehydrated values, set on a real node, persist across save+reload.
   */
  public function testRehydratedValuesSurviveSaveAndReload(): void {
    $block = $this->createBlock('Section block');
    $matcher = $this->container->get(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      [
        'layout_id' => 'layout_onecol',
        'layout_settings' => ['label' => 'Hero section'],
        'components' => [
          [
            'uuid' => 'comp-persistent',
            'plugin_id' => 'inline_block:hero',
            'region' => 'content',
            'weight' => 3,
            'configuration' => [
              'id' => 'inline_block:hero',
              'provider' => 'layout_builder',
              'label' => 'Reloaded',
              'block_uuid' => (string) $block->uuid(),
            ],
          ],
        ],
      ],
    ]);

    $node = $this->createLandingNode();
    $node->set('layout_builder__layout', $result['values']);
    $node->save();

    $reloaded = Node::load($node->id());
    $items = $reloaded->get('layout_builder__layout');
    $this->assertCount(1, $items);
    $section = $items->get(0)->getValue()['section'];
    $this->assertInstanceOf(Section::class, $section);
    $this->assertSame('layout_onecol', $section->getLayoutId());
    $component = $section->getComponents()['comp-persistent'];
    $this->assertInstanceOf(SectionComponent::class, $component);
    $this->assertSame(3, $component->getWeight());
    $this->assertSame((int) $block->id(), $component->get('configuration')['block_id']);
  }

  /**
   * Serializing a rehydrated node reproduces the original input.
   *
   * After rehydrate, save and re-serialize via the Layout Builder provider,
   * the resulting payload matches the original input, modulo local block IDs.
   */
  public function testSymmetricRoundTripThroughProvider(): void {
    $block = $this->createBlock('Symmetric block');
    $matcher = $this->container->get(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $original = [
      [
        'layout_id' => 'layout_onecol',
        'layout_settings' => [],
        'components' => [
          [
            'uuid' => 'sym-1',
            'plugin_id' => 'inline_block:hero',
            'region' => 'content',
            'weight' => 0,
            'configuration' => [
              'id' => 'inline_block:hero',
              'provider' => 'layout_builder',
              'label' => 'Sym',
              'block_uuid' => (string) $block->uuid(),
            ],
          ],
        ],
      ],
    ];

    $rehydrated = $rehydrator->rehydrate('layout_builder__layout', $original);
    $node = $this->createLandingNode();
    $node->set('layout_builder__layout', $rehydrated['values']);
    $node->save();

    $provider = $this->container->get(ContentGraphProviderManagerInterface::class)
      ->getProviderForEntity($node);
    $payload = $provider->serializeForPackage($node);
    $serializedSections = $payload['fields']['layout_builder__layout']['values'];

    $this->assertSame('layout_onecol', $serializedSections[0]['layout_id']);
    $component = $serializedSections[0]['components'][0];
    $this->assertSame('sym-1', $component['uuid']);
    $this->assertSame('inline_block:hero', $component['plugin_id']);
    $this->assertSame((string) $block->uuid(), $component['configuration']['block_uuid']);
    $this->assertSame('Sym', $component['configuration']['label']);
  }

  /**
   * A packaged inline block missing on the target drops the component.
   *
   * When the block UUID does not exist on the target the component is dropped
   * with a warning instead of crashing.
   */
  public function testMissingBlockOnTargetDropsComponent(): void {
    $matcher = $this->container->get(EntityMatcherInterface::class);
    $rehydrator = new LayoutSectionRehydrator($matcher);

    $result = $rehydrator->rehydrate('layout_builder__layout', [
      [
        'layout_id' => 'layout_onecol',
        'layout_settings' => [],
        'components' => [
          [
            'uuid' => 'missing-1',
            'plugin_id' => 'inline_block:hero',
            'region' => 'content',
            'weight' => 0,
            'configuration' => [
              'block_uuid' => '00000000-0000-0000-0000-000000000000',
            ],
          ],
        ],
      ],
    ]);

    $section = $result['values'][0]['section'];
    $this->assertSame([], $section->getComponents());
    $this->assertNotEmpty($result['warnings']);
  }

  /**
   * Creates and saves a non-reusable hero block_content entity.
   */
  private function createBlock(string $label): BlockContent {
    $block = BlockContent::create([
      'type' => 'hero',
      'info' => $label,
      'reusable' => FALSE,
    ]);
    $block->save();
    return $block;
  }

  /**
   * Creates and saves a published landing node with an author.
   */
  private function createLandingNode(): Node {
    $author = User::create(['name' => 'rehydrate-' . bin2hex(random_bytes(3)), 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'landing',
      'title' => 'rehydrate test node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();
    return $node;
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
