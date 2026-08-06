<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\trash\TrashManagerInterface;

/**
 * Keeps one send action per entity type a deletion can be dispatched for.
 *
 * The trash listing is the only screen where deleted content is visible
 * and therefore selectable. It is a View, but it uses core's bulk form
 * rather than Views Bulk Operations, and core's bulk form offers `action`
 * **config entities** — a plugin nothing has instantiated as config does
 * not appear. So the actions have to exist, and something has to create
 * them.
 *
 * One per entity type, and no more. Core's BulkForm filters offered
 * actions by `$action->getType() == $entity_type`, so a single action
 * cannot serve two listings; that multiplier is core's and unavoidable.
 * The destination is *not* a second multiplier, because the action hands
 * off to a form that asks — see SendToStagingAction.
 *
 * Which types qualify needs two conditions, and both are necessary. Trash
 * has to manage the type, or there is no deletion to promote. And
 * content_graph has to graph it, or there is nothing to promote it with:
 * an excluded type is never indexed, so the traversal cannot reach it and
 * the package builder has nothing to package. An action offered for such a
 * type is one that fails at dispatch.
 *
 * The two settings routinely disagree. Trash is a site-wide "can this be
 * undeleted" decision, while content_graph's scope is about what belongs
 * in a promotion package — path aliases and menu links being the usual
 * examples, kept out of the graph because they are derived from the
 * content that carries them and travel inside it rather than as roots.
 */
final class SendActionSynchronizer {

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
    private readonly ConfigFactoryInterface $configFactory,
    TranslationInterface $stringTranslation,
  ) {
    $this->setStringTranslation($stringTranslation);
  }

  /**
   * Reconciles the send actions with what is currently dispatchable.
   *
   * Creates what is missing and removes what no longer qualifies, so
   * disabling Trash for a type or dropping it from the graph withdraws the
   * action rather than leaving one that fails at dispatch.
   */
  public function sync(): void {
    $storage = $this->entityTypeManager->getStorage('action');
    $wanted = $this->dispatchableEntityTypes();

    foreach ($wanted as $entityTypeId) {
      $id = self::ID_PREFIX . $entityTypeId;
      if ($storage->load($id) !== NULL) {
        continue;
      }
      $storage->create([
        'id' => $id,
        'label' => $this->t('Send to a remote destination'),
        'type' => $entityTypeId,
        'plugin' => 'content_graph_staging_send:' . $entityTypeId,
      ])->save();
    }

    $stale = [];
    foreach ($storage->loadMultiple() as $id => $action) {
      $id = (string) $id;
      if (!str_starts_with($id, self::ID_PREFIX)) {
        continue;
      }
      if (!in_array(substr($id, strlen(self::ID_PREFIX)), $wanted, TRUE)) {
        $stale[$id] = $action;
      }
    }
    if ($stale !== []) {
      $storage->delete($stale);
    }
  }

  /**
   * The action config entity ID for one entity type, if it exists.
   */
  public function actionIdFor(string $entityTypeId): ?string {
    $id = self::ID_PREFIX . $entityTypeId;
    return $this->entityTypeManager->getStorage('action')->load($id) !== NULL ? $id : NULL;
  }

  /**
   * The entity types a deletion can actually be dispatched for.
   *
   * @return list<string>
   *   Entity type IDs.
   */
  private function dispatchableEntityTypes(): array {
    // Trash is optional despite being a hard dependency of this module, so
    // the container still compiles where it is absent — kernel tests that
    // name this module without naming Trash, most of all.
    if ($this->trashManager === NULL) {
      return [];
    }
    $excluded = $this->configFactory->get('content_graph.settings')->get('disabled_entity_types') ?? [];
    $excluded = is_array($excluded) ? $excluded : [];

    return array_values(array_filter(
      $this->trashManager->getEnabledEntityTypes(),
      fn (string $id): bool => $this->entityTypeManager->hasDefinition($id)
        && !in_array($id, $excluded, TRUE),
    ));
  }

}
