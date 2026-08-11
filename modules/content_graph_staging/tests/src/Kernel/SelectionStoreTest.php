<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\SelectionStore;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers carrying a bulk selection across the redirect to the send form.
 *
 * Two bulk forms feed this and they behave differently, which is the whole
 * reason it is a class rather than a line. Core's BulkForm executes the
 * action and then redirects, so the roots arrive from the action and land
 * in this module's own tempstore. Views Bulk Operations redirects *without*
 * executing, keeping its selection in its own shared tempstore keyed by
 * view and display — so from `/admin/content` there is nothing in ours and
 * VBO's has to be read instead.
 *
 * Reading VBO's store rather than copying it is deliberate: VBO owns
 * selection state, including select-all-across-pages, and a copy would be
 * a second answer that could disagree.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class SelectionStoreTest extends KernelTestBase {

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
   * The store under test.
   */
  private SelectionStore $store;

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

    // A real account, because both tempstores key on the current user and
    // the anonymous default would collide across users on a real site.
    $account = User::create(['name' => 'selector', 'status' => 1]);
    $account->save();
    $this->container->get('current_user')->setAccount($account);

    $this->store = $this->container->get('content_graph_staging.selection_store');
  }

  /**
   * A selection stored by the action survives to be read back.
   *
   * This is the trash-listing path: core's BulkForm runs the action, which
   * stores the roots, then redirects to the form.
   */
  public function testOwnSelectionRoundTrips(): void {
    $roots = [
      ['entity_type' => 'node', 'uuid' => '11111111-1111-1111-1111-111111111111'],
      ['entity_type' => 'media', 'uuid' => '22222222-2222-2222-2222-222222222222'],
    ];

    $this->store->set($roots);

    $this->assertSame($roots, $this->store->get());
  }

  /**
   * Clearing means the next visitor to the form inherits nothing.
   */
  public function testClearEmptiesTheSelection(): void {
    $this->store->set([['entity_type' => 'node', 'uuid' => 'abc']]);
    $this->store->clear();

    $this->assertSame([], $this->store->get());
  }

  /**
   * A VBO selection is read from VBO's tempstore and resolved to uuids.
   *
   * VBO stores local entity IDs, and the packager works in uuids, so the
   * IDs have to be resolved. This is the `/admin/content` path and the one
   * that had never been run: the tempstore is keyed by view *and* display,
   * and getting that key wrong finds nothing at all, silently.
   */
  public function testVboSelectionIsReadAndResolvedToUuids(): void {
    $first = Node::create(['type' => 'page', 'title' => 'vbo one']);
    $first->save();
    $second = Node::create(['type' => 'page', 'title' => 'vbo two']);
    $second->save();

    $this->seedVboSelection('content', 'page_1', [$first, $second]);

    $this->assertSame(
      [
        ['entity_type' => 'node', 'uuid' => (string) $first->uuid()],
        ['entity_type' => 'node', 'uuid' => (string) $second->uuid()],
      ],
      $this->store->get('content', 'page_1'),
    );
  }

  /**
   * The display is part of the key, not decoration.
   *
   * Asking with the wrong display — or without one — must not silently
   * return another display's selection, and must not find this one.
   */
  public function testVboSelectionIsScopedToViewAndDisplay(): void {
    $node = Node::create(['type' => 'page', 'title' => 'scoped']);
    $node->save();
    $this->seedVboSelection('content', 'page_1', [$node]);

    $this->assertSame([], $this->store->get('content', 'block_1'), 'Wrong display finds nothing.');
    $this->assertSame([], $this->store->get('other_view', 'page_1'), 'Wrong view finds nothing.');
    $this->assertSame([], $this->store->get('content'), 'A view without a display cannot form the key.');
    $this->assertNotSame([], $this->store->get('content', 'page_1'), 'The right pair still works.');
  }

  /**
   * Arriving from a view reads that view's selection, not a stale one.
   *
   * This is the bug that found itself in use: selecting eight nodes on
   * /admin/content produced a confirm page listing one, and sent that one.
   * Our own store held a single root left behind by an abandoned flow, and
   * preferring whichever store was non-empty meant the stale entry won.
   *
   * The route decides. A view and display in the URL mean Views Bulk
   * Operations sent us, so its selection is the only correct answer —
   * whatever else is lying around.
   */
  public function testArrivingFromViewIgnoresStaleOwnSelection(): void {
    $stale = Node::create(['type' => 'page', 'title' => 'stale']);
    $stale->save();
    $this->store->set([['entity_type' => 'node', 'uuid' => (string) $stale->uuid()]]);

    $first = Node::create(['type' => 'page', 'title' => 'really selected one']);
    $first->save();
    $second = Node::create(['type' => 'page', 'title' => 'really selected two']);
    $second->save();
    $this->seedVboSelection('content', 'page_1', [$first, $second]);

    $this->assertSame(
      [
        ['entity_type' => 'node', 'uuid' => (string) $first->uuid()],
        ['entity_type' => 'node', 'uuid' => (string) $second->uuid()],
      ],
      $this->store->get('content', 'page_1'),
      'The whole selection has to arrive, and a leftover must not displace it.',
    );
  }

  /**
   * A multi-entity selection arrives whole rather than truncated.
   *
   * Guards the count specifically, since the reported symptom was a
   * selection of several turning into one.
   */
  public function testMultipleSelectionArrivesComplete(): void {
    $nodes = [];

    foreach (['one', 'two', 'three', 'four', 'five'] as $title) {
      $node = Node::create(['type' => 'page', 'title' => $title]);
      $node->save();
      $nodes[] = $node;
    }

    $this->seedVboSelection('content', 'page_1', $nodes);

    $this->assertCount(5, $this->store->get('content', 'page_1'));
  }

  /**
   * Clearing after a VBO send clears VBO's store too.
   *
   * Views Bulk Operations clears its own selection in its own confirm form.
   * Replacing that form with ours means its cleanup never runs, so ours has
   * to do it — otherwise the selection outlives the send: rows stay ticked
   * on the listing, and revisiting the form offers to send the same content
   * a second time.
   */
  public function testClearAlsoClearsTheVboSelection(): void {
    $node = Node::create(['type' => 'page', 'title' => 'sent already']);
    $node->save();
    $this->seedVboSelection('content', 'page_1', [$node]);

    $this->assertNotSame([], $this->store->get('content', 'page_1'), 'Precondition: it is there to clear.');

    $this->store->clear('content', 'page_1');

    $this->assertSame(
      [],
      $this->store->get('content', 'page_1'),
      'A sent selection must not survive to be sent again.',
    );
  }

  /**
   * Clearing without a view leaves other views' selections alone.
   *
   * The trash listing goes through core's bulk form and carries no view in
   * its route, so a send from there must not wipe a selection someone has
   * built up on another screen.
   */
  public function testClearWithoutViewLeavesVboSelectionsAlone(): void {
    $node = Node::create(['type' => 'page', 'title' => 'unrelated']);
    $node->save();
    $this->seedVboSelection('content', 'page_1', [$node]);
    $this->store->set([['entity_type' => 'node', 'uuid' => 'from-trash-listing']]);

    $this->store->clear();

    $this->assertSame([], $this->store->get(), 'Our own selection is cleared.');
    $this->assertNotSame(
      [],
      $this->store->get('content', 'page_1'),
      'Another screen\'s selection is not ours to discard.',
    );
  }

  /**
   * A trashed entity resolves, which is the point of the whole feature.
   *
   * An ordinary load cannot see it, so without Trash standing aside a
   * selection of deletions would resolve to nothing and the form would
   * report an empty selection.
   */
  public function testTrashedEntitiesResolve(): void {
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $account = User::create(['name' => 'trash selector', 'status' => 1]);
    $account->save();
    $this->container->get('current_user')->setAccount($account);

    $node = Node::create(['type' => 'page', 'title' => 'to be trashed']);
    $node->save();
    $uuid = (string) $node->uuid();
    $id = (string) $node->id();
    $node->delete();

    $this->assertSame(
      [],
      $this->container->get('entity_type.manager')->getStorage('node')->loadMultiple([$id]),
      'Precondition: an ordinary load cannot see it.',
    );

    $this->seedVboSelectionRaw('content', 'page_1', [[$id, 'en', 'node']]);

    $this->assertSame(
      [['entity_type' => 'node', 'uuid' => $uuid]],
      $this->container->get('content_graph_staging.selection_store')->get('content', 'page_1'),
      'A deletion selected on a listing has to resolve, or it cannot be sent.',
    );
  }

  /**
   * Helper: writes a VBO selection for the given entities.
   */
  private function seedVboSelection(string $viewId, string $displayId, array $entities): void {
    $list = [];
    foreach ($entities as $entity) {
      $list[] = [(string) $entity->id(), $entity->language()->getId(), $entity->getEntityTypeId()];
    }
    $this->seedVboSelectionRaw($viewId, $displayId, $list);
  }

  /**
   * Helper: writes a VBO selection from raw list rows.
   *
   * Mirrors ViewsBulkOperationsTempstoreTrait: the collection is
   * `views_bulk_operations_{view_id}_{display_id}` and each list entry is
   * the decoded bulk-form key, [entity_id, langcode, entity_type_id].
   */
  private function seedVboSelectionRaw(string $viewId, string $displayId, array $list): void {
    $keyed = [];
    foreach ($list as $item) {
      $keyed[base64_encode(json_encode($item))] = $item;
    }
    $this->container->get('tempstore.private')
      ->get('views_bulk_operations_' . $viewId . '_' . $displayId)
      ->set((string) $this->container->get('current_user')->id(), ['list' => $keyed]);
  }

}
