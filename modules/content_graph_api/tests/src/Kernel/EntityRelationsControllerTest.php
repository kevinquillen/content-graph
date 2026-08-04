<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_api\Kernel;

use Drupal\content_graph_api\Controller\EntityRelationsController;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the relations endpoint's cost is bounded.
 *
 * This endpoint's cost is set by how popular the anchor entity is rather
 * than by anything the caller asks for, and popularity has no ceiling.
 * Measured on a real site, one file carried 4,641 incoming edges and one
 * user 4,337, so a single unauthenticated-shaped GET would have loaded and
 * serialized thousands of neighbours.
 *
 * It is also the only GET route in this module, so it is the one Dynamic
 * Page Cache will actually store, which makes both the bound and the
 * cacheability worth pinning here rather than assuming.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class EntityRelationsControllerTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_api',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The anchor entity whose neighbours are queried.
   */
  private Node $anchor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system', 'content_graph_api']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createUser();

    $this->anchor = Node::create(['type' => 'article', 'title' => 'anchor', 'status' => 1]);
    $this->anchor->save();
  }

  /**
   * A popular anchor is capped rather than returned whole.
   */
  public function testIncomingEdgesAreCappedAndReported(): void {
    $this->seedIncomingEdges(101);

    $payload = $this->relations();

    $this->assertCount(100, $payload['incoming'], 'The cap is applied.');
    $this->assertTrue($payload['truncated'], 'And the consumer is told it was applied.');
    $this->assertSame(100, $payload['edge_limit']);
  }

  /**
   * An ordinary anchor is returned complete and not flagged.
   *
   * Without this the cap could be reporting truncation on every request
   * and the test above would not notice.
   */
  public function testSmallResultIsCompleteAndNotFlagged(): void {
    $this->seedIncomingEdges(3);

    $payload = $this->relations();

    $this->assertCount(3, $payload['incoming']);
    $this->assertFalse($payload['truncated']);
  }

  /**
   * The response is cacheable and declares what it varied on.
   */
  public function testResponseIsCacheable(): void {
    $this->seedIncomingEdges(2);
    $account = $this->createUser(['access content', 'access content graph api']);
    $this->setCurrentUser($account);

    $response = EntityRelationsController::create($this->container)
      ->relations('node', (string) $this->anchor->uuid());

    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertNotSame([], $response->getCacheableMetadata()->getCacheContexts());
  }

  /**
   * Helper: invokes the controller and decodes the payload.
   */
  private function relations(): array {
    $this->setCurrentUser($this->createUser(['access content', 'access content graph api']));
    $response = EntityRelationsController::create($this->container)
      ->relations('node', (string) $this->anchor->uuid());
    return json_decode((string) $response->getContent(), TRUE);
  }

  /**
   * Helper: gives the anchor $count real inbound neighbours.
   *
   * Real nodes rather than seeded rows, because the neighbours have to
   * survive the access filter to reach the payload.
   */
  private function seedIncomingEdges(int $count): void {
    $db = $this->container->get('database');
    $now = 1785440563;
    for ($i = 0; $i < $count; $i++) {
      $source = Node::create(['type' => 'article', 'title' => 'referrer ' . $i, 'status' => 1]);
      $source->save();
      $db->insert('content_graph_edge')->fields([
        'source_entity_type' => 'node',
        'source_uuid' => (string) $source->uuid(),
        'source_revision_id' => (string) $source->getRevisionId(),
        'source_langcode' => $source->language()->getId(),
        'field_name' => 'field_ref',
        'field_type' => 'entity_reference',
        'delta' => 0,
        'target_entity_type' => 'node',
        'target_uuid' => (string) $this->anchor->uuid(),
        'edge_kind' => 'entity_reference',
        'required' => 0,
        'created_at' => $now,
      ])->execute();
    }
  }

}
