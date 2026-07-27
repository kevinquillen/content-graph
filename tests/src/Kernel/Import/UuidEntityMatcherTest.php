<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests UuidEntityMatcher resolution against the target site.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class UuidEntityMatcherTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'field', 'filter', 'node', 'system', 'text', 'user'];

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
  }

  /**
   * Matching by UUID returns the live entity.
   */
  public function testReturnsLiveEntityForKnownUuid(): void {
    $author = User::create(['name' => 'matcher author', 'status' => 1]);
    $author->save();
    $node = Node::create(['type' => 'article', 'title' => 'matched', 'uid' => $author->id(), 'status' => 1]);
    $node->save();

    $matcher = $this->container->get(EntityMatcherInterface::class);
    $matched = $matcher->match('node', (string) $node->uuid());
    $this->assertNotNull($matched);
    $this->assertSame((string) $node->uuid(), (string) $matched->uuid());
    $this->assertSame((string) $node->id(), (string) $matched->id());
  }

  /**
   * Returns NULL for unknown UUIDs without throwing.
   */
  public function testReturnsNullForUnknownUuid(): void {
    $matcher = $this->container->get(EntityMatcherInterface::class);
    $this->assertNull($matcher->match('node', 'unknown-uuid-' . bin2hex(random_bytes(8))));
  }

  /**
   * Returns NULL for unknown entity types without throwing.
   */
  public function testReturnsNullForUnknownEntityType(): void {
    $matcher = $this->container->get(EntityMatcherInterface::class);
    $this->assertNull($matcher->match('nonexistent_type', 'whatever'));
  }

}
