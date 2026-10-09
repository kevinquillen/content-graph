<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\TrashBridge;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Reconciles a target entity's trash state with the packaged one.
 *
 * Deletion promotes as state, not as an event: Trash leaves the entity in
 * place and records a `deleted` timestamp, so the ordinary create/update
 * path already carries the value. What it does not carry is the rest of
 * what Trash does around a soft delete, and that is what this adds.
 *
 * Two gaps, both of which show up only once a real target is involved.
 *
 * **Trash's handlers do not run.** Writing `deleted` as a plain field
 * value trashes the row and nothing else. Locally, Trash also runs its
 * handler and its hooks, and the default handler deletes the path aliases
 * and menu links that core would have removed on a hard delete. Without
 * that, a promoted trash leaves the target with an alias still pointing at
 * a trashed node, which a locally trashed one would not have. The
 * timestamp is still written directly rather than by calling delete(),
 * because Trash's own path stamps the request time and the source site's
 * deletion time is the value worth keeping; the handler and the hooks are
 * invoked around that write so every Trash integration sees the same
 * sequence it would locally.
 *
 * **Restore does not propagate on its own.** Restoring clears the
 * timestamp, and the serializer omits fields that serialize to nothing, so
 * a restored entity packages with no `deleted` key at all. The applier
 * only writes fields the payload contains — deliberately, since "absent
 * means leave alone" is what keeps an import from blanking everything the
 * package does not mention — so a trashed target would stay trashed
 * forever while the source showed it live. Absence has to be read as a
 * restore, and only here, where it is known that the field is Trash's and
 * that the target is currently trashed. The restore itself is handed to
 * Trash wholesale, which clears the timestamp, writes its own revision and
 * runs its pre and post restore handlers.
 *
 * Both directions no-op on an entity type Trash does not manage, so a site
 * without Trash, or with it enabled for other types only, saves exactly as
 * it did before.
 */
final readonly class TrashStateApplier {

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private ModuleHandlerInterface $moduleHandler,
    private TrashBridge $trash,
  ) {
  }

  /**
   * Whether an entity is currently in the trash.
   *
   * Callers must read this before applying the payload: the packaged
   * `deleted` value is written straight onto the entity, so afterwards the
   * field describes the source, not the target it is about to overwrite.
   */
  public function isTrashed(EntityInterface $entity): bool {
    return $this->trash->isTrashed($entity);
  }

  /**
   * Saves an entity, reconciling its trash state with the package's.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The target entity, already updated from the payload but not yet
   *   saved.
   * @param array<string, mixed> $payload
   *   The serialized entity payload.
   * @param bool $wasTrashed
   *   Whether the target was in the trash before the payload was applied,
   *   from ::isTrashed(). FALSE when the entity is being created, since a
   *   target that does not have the entity cannot have it trashed.
   * @param callable $save
   *   Performs the save. Called exactly once.
   *
   * @return list<string>
   *   Warnings to surface on the apply result.
   */
  public function saveWithTrashState(EntityInterface $entity, array $payload, bool $wasTrashed, callable $save): array {
    if (!$this->trash->managesDeletion($entity)) {
      $save();
      return [];
    }

    $willBeTrashed = $this->trash->packagedDeletionTime($payload) !== NULL;
    $handler = $this->trash->handlerFor($entity->getEntityTypeId());
    $trashing = !$wasTrashed && $willBeTrashed;

    // The payload is already applied, so the translations carrying a
    // deletion time are the ones this save is about to trash.
    $langcodes = $trashing ? $this->trash->trashedLangcodes($entity) : [];

    if ($trashing) {
      $handler?->preTrashDelete($entity, $langcodes);
      $this->invokeHook($entity, 'pre_trash_delete', $langcodes);
    }

    // A target that is already trashed has to be saved with Trash's query
    // alteration switched off: save() loads the original internally, and
    // in the active context that load cannot see the row it is updating.
    $wasTrashed ? $this->trash->executeIgnoringTrash($save) : $save();

    if ($trashing) {
      $handler?->postTrashDelete($entity, $langcodes);
      $this->invokeHook($entity, 'trash_delete', $langcodes);
      return [];
    }

    if ($wasTrashed && !$willBeTrashed) {
      return $this->restore($entity);
    }

    return [];
  }

  /**
   * Hands a restore to Trash.
   *
   * @return list<string>
   *   Warnings to surface on the apply result.
   */
  private function restore(EntityInterface $entity): array {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if (!method_exists($storage, 'restoreFromTrash')) {
      // Trash swaps in a storage handler per enabled entity type. Reaching
      // here means the field says Trash manages this type but the storage
      // says otherwise, which is the window right after trash.settings
      // changed and before the container was rebuilt.
      return [sprintf(
        'Left %s:%s in the trash: the source has restored it but this site\'s storage for %s is not Trash-aware yet. Rebuild the container and re-import.',
        $entity->getEntityTypeId(),
        (string) $entity->uuid(),
        $entity->getEntityTypeId(),
        ),
      ];
    }
    $storage->restoreFromTrash([$entity]);
    return [];
  }

  /**
   * Invokes one of Trash's storage hooks.
   *
   * Mirrors Trash's own invokeTrashHooks(), which is private, so the
   * modules implementing hook_ENTITY_TYPE_trash_delete() see a promoted
   * trash the same way they see a local one, langcodes included.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being trashed.
   * @param string $hook
   *   The hook name without its entity type or `entity_` prefix.
   * @param list<string> $langcodes
   *   The langcodes of the translations being trashed.
   */
  private function invokeHook(EntityInterface $entity, string $hook, array $langcodes): void {
    $this->moduleHandler->invokeAll($entity->getEntityTypeId() . '_' . $hook, [$entity, $langcodes]);
    $this->moduleHandler->invokeAll('entity_' . $hook, [$entity, $langcodes]);
  }

}
