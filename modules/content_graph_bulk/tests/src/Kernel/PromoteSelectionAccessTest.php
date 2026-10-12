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
 * Tests that a bulk promote selection is refused when its closure is hidden.
 *
 * The confirm form queued a batch build of whatever was selected, and the
 * builder serializes the whole closure. A refusal must leave no batch
 * behind and keep the selection, so the operator can narrow it.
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
   * The selection is refused, kept, and no batch is queued.
   */
  public function testSelectionWithHiddenDependencyIsRefused(): void {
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
    $hidden = Node::create(['type' => 'page', 'title' => 'Unpublished', 'status' => 0, 'uid' => $author->id()]);
    $hidden->save();
    $root = Node::create([
      'type' => 'page',
      'title' => 'Published root',
      'status' => 1,
      'uid' => $author->id(),
      'field_related' => ['target_id' => $hidden->id()],
    ]);
    $root->save();
    $indexer = $this->container->get('content_graph.indexer');
    foreach ([$author, $hidden, $root] as $entity) {
      $indexer->indexEntity($entity);
    }

    $this->setCurrentUser($this->createUser(['access content', 'export content graph packages']));
    $roots = [['entity_type' => 'node', 'uuid' => (string) $root->uuid()]];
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

}
