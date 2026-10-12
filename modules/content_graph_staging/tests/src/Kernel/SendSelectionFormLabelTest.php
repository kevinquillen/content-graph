<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\content_graph_staging\Form\SendSelectionForm;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the send confirmation does not label content hidden from sender.
 *
 * The selection is kept in the tempstore and can outlive the access it
 * was made with. An entity the sender can no longer view is counted with
 * those that failed to load rather than listed, so the page neither shows
 * its title nor confirms that it exists.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class SendSelectionFormLabelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'key',
    'trash',
    'views',
    'views_bulk_operations',
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * Hidden content in a stored selection is counted, never labelled.
   */
  public function testHiddenContentIsNotLabelled(): void {
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'system']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Key::create([
      'id' => 'stg_pwd',
      'label' => 'Staging password',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'secret-pw'],
    ])->save();
    StagingDestination::create([
      'id' => 'staging',
      'label' => 'Staging',
      'base_url' => 'https://staging.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'timeout_seconds' => 30,
    ])->save();

    $this->createUser();
    $hidden = Node::create(['type' => 'page', 'title' => 'Embargoed announcement', 'status' => 0]);
    $hidden->save();
    $visible = Node::create(['type' => 'page', 'title' => 'Published page', 'status' => 1]);
    $visible->save();

    $this->setCurrentUser($this->createUser(['access content', 'send content graph to staging']));
    $this->container->get('content_graph_staging.selection_store')->set([
      ['entity_type' => 'node', 'uuid' => (string) $hidden->uuid()],
      ['entity_type' => 'node', 'uuid' => (string) $visible->uuid()],
    ]);

    $form = $this->container->get('form_builder')->getForm(SendSelectionForm::class);
    $html = (string) $this->container->get('renderer')->renderInIsolation($form['selection']);

    $this->assertStringContainsString('Published page', $html);
    $this->assertStringNotContainsString('Embargoed', $html);
    $this->assertStringContainsString('1 selected item could not be loaded', $html);
  }

}
