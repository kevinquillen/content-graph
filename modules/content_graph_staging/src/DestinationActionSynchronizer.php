<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging;

use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\trash\TrashManagerInterface;

/**
 * Keeps one bulk-form action per destination, per trash-enabled type.
 *
 * The trash listing is the only screen where deleted content is visible
 * and therefore selectable, which makes it the natural place to dispatch a
 * deletion from. It is a View, but it uses core's bulk form rather than
 * Views Bulk Operations, and core's bulk form has two properties that
 * decide this design:
 *
 * - It offers `action` **config entities**, not action plugins. A plugin
 *   nothing has instantiated as config simply does not appear.
 * - It executes the chosen action immediately, with no configuration step.
 *   So there is nowhere to ask "which destination", and the answer has to
 *   be settled before the operator ever sees the dropdown.
 *
 * Hence one action per destination, generated here. The plugin stays the
 * existing per-entity-type derivative; what varies is the stored
 * configuration, since an `action` entity carries its plugin's
 * configuration and hands it over on instantiation.
 *
 * Scoped to trash-enabled entity types on purpose. These exist to serve
 * the trash listing, and generating them for all eighteen content entity
 * types would put N destinations x 18 entries into every bulk-form
 * dropdown on the site. `/admin/content` keeps the configurable Views Bulk
 * Operations action, which asks for a destination in its own step and so
 * needs only one entry.
 */
final class DestinationActionSynchronizer {

  use StringTranslationTrait;

  /**
   * Prefix for the generated action config entity IDs.
   *
   * Deliberately not ending in `_restore_action` or `_purge_action`.
   * Trash strips actions with those suffixes from every non-trash view, so
   * an ID landing on one would vanish from `/admin/content` with no
   * explanation.
   */
  private const ID_PREFIX = 'content_graph_send_';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ?TrashManagerInterface $trashManager,
    TranslationInterface $stringTranslation,
  ) {
    $this->setStringTranslation($stringTranslation);
  }

  /**
   * Creates or updates the actions for one destination.
   */
  public function sync(StagingDestinationInterface $destination): void {
    $storage = $this->entityTypeManager->getStorage('action');
    foreach ($this->trashEnabledEntityTypes() as $entityTypeId) {
      $id = $this->actionId($destination, $entityTypeId);
      $action = $storage->load($id);
      if ($action === NULL) {
        $action = $storage->create([
          'id' => $id,
          'type' => $entityTypeId,
          'plugin' => 'content_graph_staging_send:' . $entityTypeId,
        ]);
      }
      $action->set('label', $this->t('Send to @destination', [
        '@destination' => $destination->label(),
      ]));
      // The destination the operator cannot be asked for at bulk time.
      $action->set('configuration', [
        'destination_id' => (string) $destination->id(),
        'note' => '',
      ]);
      $action->save();
    }
  }

  /**
   * Removes the actions belonging to one destination.
   */
  public function delete(StagingDestinationInterface $destination): void {
    $storage = $this->entityTypeManager->getStorage('action');
    $prefix = self::ID_PREFIX . $destination->id() . '_';
    $stale = array_filter(
      $storage->loadMultiple(),
      static fn ($id): bool => str_starts_with((string) $id, $prefix),
      ARRAY_FILTER_USE_KEY,
    );
    if ($stale !== []) {
      $storage->delete($stale);
    }
  }

  /**
   * Rebuilds every destination's actions.
   *
   * Used when the set of trash-enabled entity types changes, which adds or
   * removes a listing that needs actions of its own.
   */
  public function syncAll(): void {
    $destinations = $this->entityTypeManager->getStorage('staging_destination')->loadMultiple();
    foreach ($destinations as $destination) {
      if ($destination instanceof StagingDestinationInterface) {
        $this->sync($destination);
      }
    }
  }

  /**
   * The action config entity IDs for one entity type, in destination order.
   *
   * Ordered by the destinations themselves, which the collection page sorts
   * by drag weight. Returning them in that order is what lets the trash
   * listing's dropdown follow it.
   *
   * @return list<string>
   *   Action config entity IDs that exist, ordered.
   */
  public function actionIdsFor(string $entityTypeId): array {
    $storage = $this->entityTypeManager->getStorage('staging_destination');
    $destinations = $storage->loadMultiple();
    // ConfigEntityBase::sort() reads the weight property, so the drag
    // order on the collection page is the order here.
    uasort($destinations, [StagingDestination::class, 'sort']);

    $actionStorage = $this->entityTypeManager->getStorage('action');
    $ids = [];
    foreach ($destinations as $destination) {
      if (!$destination instanceof StagingDestinationInterface) {
        continue;
      }
      $id = $this->actionId($destination, $entityTypeId);
      if ($actionStorage->load($id) !== NULL) {
        $ids[] = $id;
      }
    }
    return $ids;
  }

  /**
   * Builds the action config entity ID for a destination and entity type.
   */
  private function actionId(StagingDestinationInterface $destination, string $entityTypeId): string {
    return self::ID_PREFIX . $destination->id() . '_' . $entityTypeId;
  }

  /**
   * The entity types Trash is enabled for, if Trash is installed.
   *
   * @return list<string>
   *   Entity type IDs.
   */
  private function trashEnabledEntityTypes(): array {
    // Optional despite Trash being a hard dependency of this module, so the
    // container still compiles where it is absent — kernel tests that name
    // this module without naming Trash, most of all.
    if ($this->trashManager === NULL) {
      return [];
    }
    return array_values(array_filter(
      $this->trashManager->getEnabledEntityTypes(),
      fn (string $id): bool => $this->entityTypeManager->hasDefinition($id),
    ));
  }

}
