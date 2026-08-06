<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph_staging\DestinationActionSynchronizer;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers how a deletion becomes selectable and dispatchable.
 *
 * Trashed content vanishes from the lists an editor selects from, so the
 * trash listing is the only screen it can be picked on. That listing is a
 * View, but it uses core's bulk form rather than Views Bulk Operations,
 * and core's bulk form offers `action` config entities and executes them
 * with no configuration step. Two consequences drive everything here: the
 * actions have to exist as config, and the destination has to be settled
 * before the operator sees the dropdown — hence one action per
 * destination.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class DestinationActionSynchronizerTest extends KernelTestBase {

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
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'system', 'trash']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
  }

  /**
   * Saving a destination gives the trash listing something to offer.
   *
   * Core's bulk form lists `action` config entities. A destination with no
   * action behind it cannot be dispatched to from the trash listing at
   * all, however configured it is.
   */
  public function testSavingDestinationCreatesAction(): void {
    $this->createDestination('staging_a', 'Staging A');

    $action = $this->container->get('entity_type.manager')
      ->getStorage('action')
      ->load('content_graph_send_staging_a_node');

    $this->assertNotNull($action, 'A destination must bring its own bulk action.');
    $this->assertSame('node', $action->getType(), 'Core filters bulk actions by entity type.');
    $this->assertSame(
      'staging_a',
      $action->get('configuration')['destination_id'] ?? NULL,
      'The destination has to be baked in: the bulk form never asks for it.',
    );
  }

  /**
   * Deleting a destination takes its actions with it.
   *
   * Otherwise the trash listing keeps offering a destination that no
   * longer exists, and choosing it fails at dispatch.
   */
  public function testDeletingDestinationRemovesAction(): void {
    $destination = $this->createDestination('staging_a', 'Staging A');
    $storage = $this->container->get('entity_type.manager')->getStorage('action');
    $this->assertNotNull($storage->load('content_graph_send_staging_a_node'));

    $destination->delete();

    $this->assertNull(
      $storage->loadUnchanged('content_graph_send_staging_a_node'),
      'A destination that is gone must not still be offered.',
    );
  }

  /**
   * The drag order on the collection page is the dropdown order.
   *
   * The first entry in a bulk dropdown is the one chosen by accident, and
   * this dropdown dispatches deletions, so being able to put production
   * last is a governance affordance rather than a cosmetic one.
   */
  public function testActionOrderFollowsDestinationWeight(): void {
    $this->createDestination('production', 'Production', weight: 10);
    $this->createDestination('staging_a', 'Staging A', weight: -10);

    $this->assertSame(
      [
        'content_graph_send_staging_a_node',
        'content_graph_send_production_node',
      ],
      $this->container->get(DestinationActionSynchronizer::class)->actionIdsFor('node'),
      'Lighter destinations come first.',
    );

    // Reorder, as dragging the rows would.
    $production = StagingDestination::load('production');
    $production->setWeight(-20)->save();

    $this->assertSame(
      [
        'content_graph_send_production_node',
        'content_graph_send_staging_a_node',
      ],
      $this->container->get(DestinationActionSynchronizer::class)->actionIdsFor('node'),
      'Reordering the destinations reorders the actions.',
    );
  }

  /**
   * Actions are scoped to entity types Trash actually manages.
   *
   * They exist to serve the trash listing. Generating them for every
   * content entity type would put N destinations x 18 entries into every
   * bulk dropdown on the site.
   */
  public function testActionsAreScopedToTrashEnabledEntityTypes(): void {
    $this->createDestination('staging_a', 'Staging A');
    $storage = $this->container->get('entity_type.manager')->getStorage('action');

    $this->assertNotNull($storage->load('content_graph_send_staging_a_node'));
    $this->assertNull(
      $storage->load('content_graph_send_staging_a_user'),
      'User is not trash-enabled here, so it gets no send action.',
    );
  }

  /**
   * The generated IDs avoid the suffixes Trash strips elsewhere.
   *
   * Trash removes any action whose ID ends in _restore_action or
   * _purge_action from every non-trash view. An ID landing on one would
   * disappear from /admin/content with no explanation.
   */
  public function testGeneratedIdsAvoidTheSuffixesTrashStrips(): void {
    $this->createDestination('restore', 'Restore');

    foreach ($this->container->get(DestinationActionSynchronizer::class)->actionIdsFor('node') as $id) {
      $this->assertStringEndsNotWith('_restore_action', $id);
      $this->assertStringEndsNotWith('_purge_action', $id);
    }
  }

  /**
   * Helper: creates and saves a destination.
   */
  private function createDestination(string $id, string $label, int $weight = 0): StagingDestination {
    $destination = StagingDestination::create([
      'id' => $id,
      'label' => $label,
      'base_url' => 'https://' . $id . '.example.com',
      'auth_username' => 'editor',
      'key_id' => 'whatever',
      'timeout_seconds' => 30,
      'weight' => $weight,
    ]);
    $destination->save();
    return $destination;
  }

}
