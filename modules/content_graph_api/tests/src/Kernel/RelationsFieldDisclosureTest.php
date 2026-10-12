<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_api\Kernel;

use Drupal\content_graph_access_test\Hook\RestrictedFieldAccessHooks;
use Drupal\content_graph_api\Controller\EntityRelationsController;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the relations endpoint returns no field values at all.
 *
 * It read the anchor's row straight from content_graph_entity and returned
 * it as `entity`, stored document included. That document holds every
 * field value, filtered only by the sensitive-field denylist, so a caller
 * allowed the entity but not one of its fields could read the field here.
 * The endpoint's contract is structure only, so even a caller allowed the
 * field gets no document.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class RelationsFieldDisclosureTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_access_test',
    'content_graph_api',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The anchor, carrying a restricted field and a reference to a neighbour.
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
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    foreach ([RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'string', 'field_related' => 'entity_reference'] as $name => $type) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => $type,
        'settings' => $type === 'entity_reference' ? ['target_type' => 'node'] : [],
      ])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'article'])->save();
    }

    $this->createUser();
    $neighbour = Node::create([
      'type' => 'article',
      'title' => 'neighbour',
      'status' => 1,
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'neighbour classified',
    ]);
    $neighbour->save();
    $this->anchor = Node::create([
      'type' => 'article',
      'title' => 'anchor',
      'status' => 1,
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'anchor classified',
      'field_related' => ['target_id' => $neighbour->id()],
    ]);
    $this->anchor->save();

    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($neighbour);
    $indexer->indexEntity($this->anchor);
  }

  /**
   * The projection holds the value, so the endpoint could leak it.
   *
   * Without this, the assertions below could pass simply because nothing
   * was ever stored.
   */
  public function testProjectionDocumentHoldsTheRestrictedValue(): void {
    $row = $this->container->get('content_graph.database')
      ->rows('content_graph_entity', ['uuid' => (string) $this->anchor->uuid()])[0];

    $this->assertStringContainsString('anchor classified', (string) $row['document']);
  }

  /**
   * A caller denied the field gets neither the document nor the value.
   */
  public function testRestrictedFieldIsNotDisclosed(): void {
    $body = $this->relations($this->createUser(['access content', 'access content graph api']));

    $this->assertArrayNotHasKey('document', json_decode($body, TRUE)['entity']);
    $this->assertStringNotContainsString('classified', $body);
  }

  /**
   * A caller allowed the field still gets no document: values are not offered.
   */
  public function testNoDocumentEvenWhenTheFieldIsReadable(): void {
    $body = $this->relations($this->createUser([
      'access content',
      'access content graph api',
      RestrictedFieldAccessHooks::PERMISSION,
    ]));

    $this->assertArrayNotHasKey('document', json_decode($body, TRUE)['entity']);
    $this->assertStringNotContainsString('classified', $body);
  }

  /**
   * Calls the relations endpoint for the anchor as the given account.
   */
  private function relations(AccountInterface $account): string {
    $this->setCurrentUser($account);
    $response = EntityRelationsController::create($this->container)
      ->relations('node', (string) $this->anchor->uuid());
    $this->assertSame(200, $response->getStatusCode());

    return (string) $response->getContent();
  }

}
