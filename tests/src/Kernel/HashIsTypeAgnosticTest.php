<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the hash depends on values, never on their PHP type.
 *
 * A field value's PHP type depends on how the entity reached memory. An
 * entity just saved still holds what the caller put there, so `status` is
 * boolean TRUE and `changed` is an int. The same entity loaded back from
 * MySQL holds strings, "1" and "1785440563". Both are the same content.
 *
 * That distinction is not exotic; both paths are normal here. The save
 * hooks index the object they are handed, which is the in-memory one, and
 * that happens on the source when an author saves and on the target when
 * an import writes the entity. The queue worker and rebuild load from the
 * database instead.
 *
 * Before this was canonicalized, json_encode rendered the two forms
 * differently, so identical content hashed differently depending on which
 * path had touched it. Two sites then disagreed about content that matched
 * exactly, which surfaced as pushes reporting success while shipping
 * nothing, and as a spurious conflict on the push after every import.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class HashIsTypeAgnosticTest extends KernelTestBase {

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
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * An entity hashes the same in memory as it does reloaded.
   *
   * This is the cross-site property stated within one site: the source
   * hashes what it just saved, the target hashes what it just wrote or
   * what it later loads, and all of those must agree.
   */
  public function testInMemoryAndReloadedEntitiesHashAlike(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    // Native PHP types, which is what an entity holds until something
    // reads it back through the database driver.
    $node = $storage->create([
      'type' => 'article',
      'title' => 'type agnostic node',
      'status' => TRUE,
      'promote' => FALSE,
    ]);
    $node->save();

    $this->assertIsBool(
      $node->get('status')->value,
      'Precondition: a freshly saved entity still holds native types.',
    );

    $inMemory = $this->hashOf($node);

    $storage->resetCache([$node->id()]);
    $reloaded = $storage->load($node->id());

    $this->assertIsString(
      $reloaded->get('status')->value,
      'Precondition: a reloaded entity holds database strings.',
    );

    $this->assertSame(
      $inMemory,
      $this->hashOf($reloaded),
      'The same content must hash identically whether saved or reloaded.',
    );
  }

  /**
   * Booleans canonicalize to the database spelling, not PHP's.
   *
   * Casting a boolean with (string) yields "" for FALSE, which would
   * collide with an empty value rather than matching MySQL's "0".
   */
  public function testFalseCanonicalizesToZeroNotEmptyString(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->create([
      'type' => 'article',
      'title' => 'false boolean node',
      'status' => TRUE,
      'promote' => FALSE,
    ]);
    $node->save();

    $normalized = $this->container->get('content_graph.normalizer')->normalize($node);
    $promote = $normalized['fields']['promote']['values'][0]['value'] ?? NULL;

    $this->assertSame('0', $promote, 'FALSE must canonicalize to "0", matching the stored form.');
  }

  /**
   * A real content change must still move the hash.
   *
   * Guards against canonicalizing so aggressively that distinct values
   * collapse together and edits stop being detected.
   */
  public function testCanonicalizationStillDetectsRealChanges(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->create(['type' => 'article', 'title' => 'before', 'status' => TRUE]);
    $node->save();
    $before = $this->hashOf($node);

    $node->setTitle('after');
    $node->save();

    $this->assertNotSame($before, $this->hashOf($node), 'A title change must still move the hash.');
  }

  /**
   * Helper: hashes an entity the way GraphIndexer does.
   */
  private function hashOf($entity): string {
    $normalizer = $this->container->get('content_graph.normalizer');
    $provider = $this->container->get('plugin.manager.content_graph_provider')
      ->getProviderForEntity($entity);

    $payload = $normalizer->normalize($entity) + ['provider' => $provider->normalize($entity) ?? []];
    $hashable = $provider->hashableFields($entity);
    if (is_array($hashable)) {
      $payload['fields'] = array_intersect_key($payload['fields'], array_flip($hashable));
    }
    unset($payload['id']);
    return $normalizer->hash($payload);
  }

}
