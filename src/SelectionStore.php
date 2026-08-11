<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;

/**
 * Carries a bulk selection from a listing to the send form.
 *
 * A bulk form cannot ask which destination to send to, so the selection
 * has to survive one redirect. Core's pattern for this is a private
 * tempstore plus `confirm_form_route_name`, and that is what this is.
 *
 * It reads two shapes because two bulk forms feed it. Core's BulkForm
 * executes the action and then redirects, so the roots arrive here from
 * the action itself. Views Bulk Operations redirects *without* executing,
 * keeping its own selection in its own shared tempstore, so arriving from
 * `/admin/content` there is nothing in ours and VBO's has to be read
 * instead.
 *
 * Reading VBO's store rather than mirroring it is deliberate: VBO owns
 * selection state including "select all across pages", and a copy would be
 * a second answer that can disagree with the first.
 *
 * The collection is injected rather than fixed because more than one bulk
 * action uses this. Sharing one collection would let a pending promote
 * selection be picked up by the remote dispatch form, and vice versa, so
 * each consumer registers its own instance under its own name.
 */
final class SelectionStore {

  public function __construct(
    private readonly PrivateTempStoreFactory $privateTempStoreFactory,
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TrashBridge $trash,
    private readonly string $collection,
  ) {
  }

  /**
   * Stores a selection for the current user.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The selected entities, as package roots.
   */
  public function set(array $roots): void {
    $this->privateTempStoreFactory->get($this->collection)->set($this->key(), $roots);
  }

  /**
   * Returns the pending selection, from whichever bulk form produced it.
   *
   * @param string|null $viewId
   *   The view the form was reached from, used to locate VBO's tempstore.
   * @param string|null $displayId
   *   The display of that view. Required alongside $viewId, because VBO
   *   keys its tempstore by both.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   The selected entities as package roots. Empty when nothing is
   *   pending, which is what a directly-visited form looks like.
   */
  public function get(?string $viewId = NULL, ?string $displayId = NULL): array {
    // Which store to read is decided by how the form was reached, not by
    // which one happens to hold something. Views Bulk Operations redirects
    // with a view and display; core's bulk form redirects with neither.
    //
    // Preferring whichever was non-empty was wrong, and produced the
    // symptom that found it: a selection abandoned on one screen stays in
    // our store and then wins over a real VBO selection made later, so the
    // form listed one stale entity and sent that instead of the eight the
    // operator had ticked.
    if ($viewId !== NULL && $displayId !== NULL) {
      return $this->fromViewsBulkOperations($viewId, $displayId);
    }

    $own = $this->privateTempStoreFactory->get($this->collection)->get($this->key());

    return is_array($own) ? $own : [];
  }

  /**
   * Clears the pending selection once it has been acted on.
   */
  public function clear(?string $viewId = NULL, ?string $displayId = NULL): void {
    $this->privateTempStoreFactory->get($this->collection)->delete($this->key());

    // Views Bulk Operations clears its own store in its own confirm form.
    // Replacing that form with ours means its cleanup never runs, so it has
    // to happen here — otherwise the selection survives the send: the rows
    // stay ticked on the listing, and revisiting the form offers to send
    // the same content again.
    if ($viewId !== NULL && $displayId !== NULL) {
      $this->privateTempStoreFactory
        ->get('views_bulk_operations_' . $viewId . '_' . $displayId)
        ->delete((string) $this->currentUser->id());
    }
  }

  /**
   * Reads a selection out of Views Bulk Operations' tempstore.
   *
   * A *private* tempstore named
   * `views_bulk_operations_{view_id}_{display_id}`, keyed by user id — per
   * ViewsBulkOperationsTempstoreTrait, which types its property as
   * PrivateTempStore. Reading the shared store of the same name finds
   * nothing and reports no error, so a VBO selection was simply invisible
   * here until this was corrected.
   *
   * VBO stores each entry as the decoded bulk-form key: a JSON array of
   * [entity_id, langcode, entity_type_id]. Only the local ID is there, and
   * the packager works in uuids, so they are resolved from storage.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   The selected entities as package roots.
   */
  private function fromViewsBulkOperations(string $viewId, string $displayId): array {
    $data = $this->privateTempStoreFactory
      ->get('views_bulk_operations_' . $viewId . '_' . $displayId)
      ->get((string) $this->currentUser->id());

    $list = is_array($data) && isset($data['list']) && is_array($data['list']) ? $data['list'] : [];

    if ($list === []) {
      return [];
    }

    $byType = [];
    foreach ($list as $item) {
      // [entity_id, langcode, entity_type_id] is VBO's shape. Tolerated as
      // an object too, since it arrives from json_decode without assoc.
      $item = is_object($item) ? array_values((array) $item) : $item;

      if (!is_array($item) || !isset($item[0], $item[2])) {
        continue;
      }

      $byType[(string) $item[2]][] = (string) $item[0];
    }

    $roots = [];
    foreach ($byType as $entityTypeId => $ids) {
      foreach ($this->loadUuids($entityTypeId, $ids) as $uuid) {
        $roots[] = ['entity_type' => $entityTypeId, 'uuid' => $uuid];
      }
    }

    return $roots;
  }

  /**
   * Resolves entity IDs to uuids for one entity type.
   *
   * @param string $entityTypeId
   *   The entity type the IDs belong to.
   * @param list<string> $ids
   *   Local entity IDs.
   *
   * @return list<string>
   *   The uuids that resolved. Missing IDs are simply absent.
   */
  private function loadUuids(string $entityTypeId, array $ids): array {
    if (!$this->entityTypeManager->hasDefinition($entityTypeId)) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage($entityTypeId);

    // With Trash standing aside, because a selection made on the trash
    // listing is entirely made of entities an ordinary load cannot see.
    $entities = $this->trash->executeIgnoringTrash(
      static fn (): array => $storage->loadMultiple($ids),
    );

    $uuids = [];

    foreach ($entities as $entity) {
      $uuid = (string) $entity->uuid();

      if ($uuid !== '') {
        $uuids[] = $uuid;
      }
    }

    return $uuids;
  }

  /**
   * Tempstore key for the current user.
   */
  private function key(): string {
    return 'selection:' . $this->currentUser->id();
  }

}
