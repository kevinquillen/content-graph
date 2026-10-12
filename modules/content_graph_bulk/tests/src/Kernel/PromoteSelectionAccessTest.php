<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_bulk\Kernel;

use Drupal\content_graph_bulk\Form\PromoteSelectionForm;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the bulk promote confirmation against the operator's current access.
 *
 * The selection is made on an access-filtered listing but kept in the
 * tempstore, so it can outlive the operator's access to what it names.
 * The confirmation must not label content the operator can no longer
 * see, and the build must be refused when the closure carries hidden
 * content, leaving no batch behind and the selection intact so it can be
 * narrowed.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PromoteSelectionAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_bulk',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
    'views',
    'views_bulk_operations',
  ];

  /**
   * A published root referencing an unpublished node.
   */
  private Node $rootNode;

  /**
   * The unpublished node.
   */
  private Node $hiddenNode;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'page'])->save();

    $this->createUser();
    $author = $this->createUser();
    $this->hiddenNode = Node::create(['type' => 'page', 'title' => 'Unpublished', 'status' => 0, 'uid' => $author->id()]);
    $this->hiddenNode->save();
    $this->rootNode = Node::create([
      'type' => 'page',
      'title' => 'Published root',
      'status' => 1,
      'uid' => $author->id(),
      'field_related' => ['target_id' => $this->hiddenNode->id()],
    ]);
    $this->rootNode->save();
    $indexer = $this->container->get('content_graph.indexer');
    foreach ([$author, $this->hiddenNode, $this->rootNode] as $entity) {
      $indexer->indexEntity($entity);
    }

    $this->setCurrentUser($this->createUser(['access content', 'export content graph packages']));
  }

  /**
   * The selection is refused, kept, and no batch is queued.
   */
  public function testSelectionWithHiddenDependencyIsRefused(): void {
    $roots = [['entity_type' => 'node', 'uuid' => (string) $this->rootNode->uuid()]];
    $store = $this->container->get('content_graph_bulk.selection_store');
    $store->set($roots);

    $state = (new FormState())->setValues(['include_private' => FALSE, 'op' => 'Build package']);
    $this->container->get('form_builder')->submitForm(PromoteSelectionForm::class, $state);

    $errors = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    $this->assertCount(1, $errors);
    $this->assertStringContainsString('"Published root"', $errors[0]);
    $this->assertSame([], batch_get(), 'No build may be queued.');
    $this->assertSame($roots, $store->get(), 'The selection is kept so it can be narrowed.');
  }

  /**
   * A stored selection naming hidden content does not show its label.
   */
  public function testConfirmationDoesNotLabelHiddenContent(): void {
    $this->container->get('content_graph_bulk.selection_store')->set([
      ['entity_type' => 'node', 'uuid' => (string) $this->hiddenNode->uuid()],
    ]);

    $form = $this->container->get('form_builder')->getForm(PromoteSelectionForm::class);
    $html = (string) $this->container->get('renderer')->renderInIsolation($form['selection']);

    $this->assertStringNotContainsString('Unpublished', $html);
    $this->assertStringContainsString('not found on this site', $html);
  }

}
