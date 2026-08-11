<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\SelectionStore;
use Drupal\content_graph_staging\SendActionSynchronizer;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\trash\TrashViewBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers how a deletion becomes selectable and dispatchable.
 *
 * Deleted content vanishes from the lists an editor selects from, so the
 * trash listing is the only screen it can be picked on. That listing uses
 * core's bulk form, which offers `action` config entities rather than
 * plugins — so the actions have to exist, and something has to make them.
 *
 * One per entity type, which is core's constraint: BulkForm filters by
 * `$action->getType() == $entity_type`. The destination is deliberately
 * *not* a second dimension; it is asked for on the form the action hands
 * off to.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class SendActionSynchronizerTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'system', 'trash']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
  }

  /**
   * Enabling Trash for a type gives that type's listing a send action.
   *
   * Saving trash.settings is the whole trigger: the set of dispatchable
   * types is derived from config rather than stored, so nothing else would
   * tell the actions the answer had changed.
   */
  public function testEnablingTrashCreatesTheAction(): void {
    $this->assertNull($this->loadAction('node'), 'Nothing to send before Trash manages anything.');

    $this->enableTrashFor(['node' => []]);

    $action = $this->loadAction('node');
    $this->assertNotNull($action, 'Enabling Trash for a type must give it a send action.');
    $this->assertSame('node', $action->getType(), 'Core filters bulk actions by entity type.');
    $this->assertSame(
      'content_graph_staging_send:node',
      $action->get('plugin'),
      'And it uses the per-entity-type derivative, not a per-destination one.',
    );
  }

  /**
   * Exactly one action per entity type, whatever the destination count.
   *
   * This is the point of the confirm-form hand-off. Baking the destination
   * into the plugin would make this N destinations x M entity types.
   */
  public function testOneActionPerEntityTypeRegardlessOfDestinations(): void {
    $this->enableTrashFor(['node' => [], 'user' => []]);

    $ids = array_keys(array_filter(
      $this->container->get('entity_type.manager')->getStorage('action')->loadMultiple(),
      static fn (string $id): bool => str_starts_with($id, 'content_graph_send_'),
      ARRAY_FILTER_USE_KEY,
    ));
    sort($ids);

    $this->assertSame(
      ['content_graph_send_node', 'content_graph_send_user'],
      $ids,
      'One per entity type, and the ID carries no destination.',
    );
  }

  /**
   * A type content_graph does not index gets no action.
   *
   * Trash and content_graph disagree routinely — path aliases are the
   * usual case, trashable but deliberately outside the graph. An action
   * for such a type is one that fails at dispatch, because the traversal
   * cannot reach an entity that was never indexed.
   */
  public function testUngraphedTypesGetNoAction(): void {
    $this->config('content_graph.settings')->set('disabled_entity_types', ['user'])->save();
    $this->enableTrashFor(['node' => [], 'user' => []]);

    $this->assertNotNull($this->loadAction('node'));
    $this->assertNull(
      $this->loadAction('user'),
      'Trashable but ungraphed means there is nothing to promote it with.',
    );
  }

  /**
   * Withdrawing a type removes its action rather than leaving it dangling.
   */
  public function testDisablingTrashRemovesTheAction(): void {
    $this->enableTrashFor(['node' => [], 'user' => []]);
    $this->assertNotNull($this->loadAction('user'));

    $this->enableTrashFor(['node' => []]);

    $this->assertNull(
      $this->loadAction('user'),
      'An action for a type that can no longer be trashed would fail at dispatch.',
    );
    $this->assertNotNull($this->loadAction('node'), 'The surviving type keeps its own.');
  }

  /**
   * The action stores the selection instead of dispatching it.
   *
   * Core's bulk form executes the action and then redirects, so the
   * selection has to survive that hop for the form to have anything to
   * send.
   */
  public function testActionStoresTheSelectionForTheForm(): void {
    $this->enableTrashFor(['node' => []]);

    $first = Node::create(['type' => 'page', 'title' => 'one']);
    $first->save();
    $second = Node::create(['type' => 'page', 'title' => 'two']);
    $second->save();

    $this->container->get('plugin.manager.action')
      ->createInstance('content_graph_staging_send:node')
      ->executeMultiple([$first, $second]);

    $this->assertSame(
      [
        ['entity_type' => 'node', 'uuid' => (string) $first->uuid()],
        ['entity_type' => 'node', 'uuid' => (string) $second->uuid()],
      ],
      $this->container->get('content_graph_staging.selection_store')->get(),
      'The whole selection has to reach the form, as package roots.',
    );
  }

  /**
   * The action actually lands on the listing Trash builds.
   *
   * Everything else here tests our side of the contract. This tests the
   * join, and it is the join that can break quietly: Trash builds the
   * trash listing as a View, adds core's bulk form with an explicit
   * two-entry `selected_actions`, and invokes hook_trash_views_build()
   * last so the list can be extended. Three separate assumptions.
   *
   * If Trash stops invoking the hook after adding its fields, renames the
   * bulk form field, or turns its action reordering into filtering, the
   * send action stops appearing and nothing else in this file notices —
   * the synchronizer would still be creating an action nobody is offered.
   */
  public function testActionReachesTheTrashListing(): void {
    $this->enableTrashFor(['node' => []]);

    $view = $this->container->get(TrashViewBuilder::class)
      ->buildView($this->container->get('entity_type.manager')->getDefinition('node'));
    $handler = $view->getHandler('default', 'field', 'node_bulk_form');

    $this->assertNotNull($handler, 'Trash still puts a bulk form on the listing.');
    $this->assertContains(
      'content_graph_send_node',
      $handler['selected_actions'] ?? [],
      'The send action must survive Trash\'s selected_actions filter, or a deletion cannot be dispatched at all.',
    );
    $this->assertContains(
      'node_restore_action',
      $handler['selected_actions'] ?? [],
      'And it must extend that list rather than replace it.',
    );
  }

  /**
   * Helper: turns Trash on for these types and re-syncs.
   */
  private function enableTrashFor(array $enabled): void {
    $this->config('trash.settings')->set('enabled_entity_types', $enabled)->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    // The subscriber fires on the save above; calling sync() again is
    // harmless and keeps the test honest about what it is asserting.
    $this->container->get(SendActionSynchronizer::class)->sync();
  }

  /**
   * Helper: loads the send action for an entity type, or NULL.
   */
  private function loadAction(string $entityTypeId): ?object {
    return $this->container->get('entity_type.manager')
      ->getStorage('action')
      ->load('content_graph_send_' . $entityTypeId);
  }

}
