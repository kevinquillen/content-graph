<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging;

use Drupal\content_graph\TrashBridge;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\TempStore\SharedTempStoreFactory;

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
 */
final class SelectionStore {

  /**
   * Collection name for this module's own tempstore.
   */
  private const COLLECTION = 'content_graph_staging_selection';

  public function __construct(
    private readonly PrivateTempStoreFactory $privateTempStoreFactory,
    private readonly SharedTempStoreFactory $sharedTempStoreFactory,
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TrashBridge $trash,
  ) {
  }

  /**
   * Stores a selection for the current user.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The selected entities, as package roots.
   */
  public function set(array $roots): void {
    $this->privateTempStoreFactory->get(self::COLLECTION)->set($this->key(), $roots);
  }

  /**
   * Returns the pending selection, from whichever bulk form produced it.
   *
   * @param string|null $viewId
   *   The view the form was reached from, used to locate VBO's tempstore.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   The selected entities as package roots. Empty when nothing is
   *   pending, which is what a directly-visited form looks like.
   */
  public function get(?string $viewId = NULL): array {
    $own = $this->privateTempStoreFactory->get(self::COLLECTION)->get($this->key());
    if (is_array($own) && $own !== []) {
      return $own;
    }
    return $viewId === NULL ? [] : $this->fromViewsBulkOperations($viewId);
  }

  /**
   * Clears the pending selection once it has been acted on.
   */
  public function clear(): void {
    $this->privateTempStoreFactory->get(self::COLLECTION)->delete($this->key());
  }

  /**
   * Reads a selection out of Views Bulk Operations' tempstore.
   *
   * VBO stores entries as delimited bulk-form keys rather than as uuids,
   * so only the entity type and ID are available here. The uuid is what
   * the packager works in, so it is resolved from storage.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   The selected entities as package roots.
   */
  private function fromViewsBulkOperations(string $viewId): array {
    $data = $this->sharedTempStoreFactory
      ->get('views_bulk_operations_' . $viewId)
      ->get($this->currentUser->id());

    $list = is_array($data) && isset($data['list']) && is_array($data['list']) ? $data['list'] : [];
    if ($list === []) {
      return [];
    }

    $byType = [];
    foreach ($list as $item) {
      // [id, langcode, entity_type_id, ...] is VBO's shape.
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
