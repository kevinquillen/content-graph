<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Plugin\ContentGraphProvider;

use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel coverage for embed discovery via the default provider.
 *
 * Discovers `<drupal-media>` and `<drupal-entity>` tags via the
 * default provider's rich-text embed integration.
 *
 * Spins up a real node entity with a body field containing embed
 * tags, runs the provider's `discoverEdges()`, and asserts the
 * embed surfaces as a discovered edge alongside the standard
 * entity_reference edges.
 *
 * Validates the full pipeline: the walker is registered as a
 * service, the DefaultEntityProvider's `create()` resolves it,
 * `discoverEdges()` walks text-shaped fields, edges land in the
 * expected shape.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class DefaultEntityProviderRichTextEmbedTest extends KernelTestBase {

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
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    // Standard body field setup. Drupal core ships a `body` field
    // on default node types via the standard install profile —
    // kernel tests don't run install profiles, so we wire it
    // manually with the canonical text_with_summary shape.
    FieldStorageConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'type' => 'text_with_summary',
    ])->save();
    FieldConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Body',
    ])->save();
  }

  /**
   * A `<drupal-media>` tag in a node body surfaces as an edge.
   */
  public function testDrupalMediaEmbedInBodySurfacesAsEdge(): void {
    $author = User::create(['name' => 'embed author', 'status' => 1]);
    $author->save();
    $mediaUuid = 'aaaaaaaa-1111-4222-8333-444444444444';
    $node = Node::create([
      'type' => 'article',
      'title' => 'embed host',
      'uid' => $author->id(),
      'status' => 1,
      'body' => [
        'value' => sprintf(
          '<p>Before</p><drupal-media data-entity-type="media" data-entity-uuid="%s" data-align="left"></drupal-media><p>After</p>',
          $mediaUuid,
        ),
        'format' => 'plain_text',
      ],
    ]);
    $node->save();

    $providerManager = $this->container->get(ContentGraphProviderManagerInterface::class);
    $provider = $providerManager->getProviderForEntity($node);
    $this->assertNotNull($provider, 'A provider must claim node entities.');
    $edges = $provider->discoverEdges($node);

    $embedEdges = array_values(array_filter(
      $edges,
      static fn (array $e): bool => $e['edge_kind'] === 'rich_text_embed',
    ));
    $this->assertCount(1, $embedEdges);
    $this->assertSame('media', $embedEdges[0]['target_entity_type']);
    $this->assertSame($mediaUuid, $embedEdges[0]['target_uuid']);
    $this->assertSame('body', $embedEdges[0]['field_name']);
    $this->assertSame('text_with_summary', $embedEdges[0]['field_type']);
  }

  /**
   * Body without embeds yields no rich_text_embed edges.
   */
  public function testBodyWithoutEmbedsProducesNoEmbedEdges(): void {
    $author = User::create(['name' => 'plain author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'plain content',
      'uid' => $author->id(),
      'status' => 1,
      'body' => ['value' => '<p>Just plain content, no media.</p>', 'format' => 'plain_text'],
    ]);
    $node->save();

    $providerManager = $this->container->get(ContentGraphProviderManagerInterface::class);
    $edges = $providerManager->getProviderForEntity($node)->discoverEdges($node);
    $embedEdges = array_filter($edges, static fn (array $e): bool => $e['edge_kind'] === 'rich_text_embed');
    $this->assertCount(0, $embedEdges);
  }

  /**
   * Multiple embeds in one body each surface with distinct deltas.
   */
  public function testMultipleEmbedsInOneBodyProduceDistinctEdges(): void {
    $author = User::create(['name' => 'multi author', 'status' => 1]);
    $author->save();
    $body = sprintf(
      '<drupal-media data-entity-type="media" data-entity-uuid="%s"></drupal-media>' .
      '<p>Middle</p>' .
      '<drupal-entity data-entity-type="node" data-entity-uuid="%s"></drupal-entity>' .
      '<drupal-media data-entity-type="media" data-entity-uuid="%s"></drupal-media>',
      'bbbb1111-1111-4222-8333-444444444444',
      'cccc2222-1111-4222-8333-444444444444',
      'dddd3333-1111-4222-8333-444444444444',
    );
    $node = Node::create([
      'type' => 'article',
      'title' => 'three embeds',
      'uid' => $author->id(),
      'status' => 1,
      'body' => ['value' => $body, 'format' => 'plain_text'],
    ]);
    $node->save();

    $providerManager = $this->container->get(ContentGraphProviderManagerInterface::class);
    $edges = $providerManager->getProviderForEntity($node)->discoverEdges($node);
    $embedEdges = array_values(array_filter(
      $edges,
      static fn (array $e): bool => $e['edge_kind'] === 'rich_text_embed',
    ));
    $this->assertCount(3, $embedEdges);
    $deltas = array_column($embedEdges, 'delta');
    $this->assertCount(3, array_unique($deltas), 'Each embed must have a distinct delta key.');
    $targetTypes = array_column($embedEdges, 'target_entity_type');
    $this->assertSame(['media', 'node', 'media'], $targetTypes);
  }

  /**
   * Embed resolves target_id when the referenced entity exists locally.
   *
   * Walker emits UUID; provider resolves to local id for callers
   * that prefer target_id. When the entity is missing, target_id
   * is NULL but the edge still emits (closure walker handles
   * missing as missing_dependency).
   */
  public function testEmbedResolvesLocalTargetIdWhenEntityExists(): void {
    // Make an actual user so the embed can resolve.
    $referencedUser = User::create([
      'name' => 'referenced',
      'uuid' => 'eeee5555-1111-4222-8333-444444444444',
      'status' => 1,
    ]);
    $referencedUser->save();

    $author = User::create(['name' => 'resolver test', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'resolves to local id',
      'uid' => $author->id(),
      'status' => 1,
      'body' => [
        'value' => '<drupal-entity data-entity-type="user" data-entity-uuid="eeee5555-1111-4222-8333-444444444444"></drupal-entity>',
        'format' => 'plain_text',
      ],
    ]);
    $node->save();

    $providerManager = $this->container->get(ContentGraphProviderManagerInterface::class);
    $edges = $providerManager->getProviderForEntity($node)->discoverEdges($node);
    $embedEdges = array_values(array_filter(
      $edges,
      static fn (array $e): bool => $e['edge_kind'] === 'rich_text_embed',
    ));
    $this->assertCount(1, $embedEdges);
    $this->assertSame((string) $referencedUser->id(), $embedEdges[0]['target_id']);
  }

}
