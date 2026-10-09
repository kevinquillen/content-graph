<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The single place content_graph talks to the Trash module.
 *
 * Trash owns soft deletion. content_graph's only job is to carry the state
 * between environments and hand it back to Trash to act on, so everything
 * that reaches into Trash lives here rather than being duck-typed at each
 * call site.
 *
 * Trash is required by the promotion modules, `content_graph_remote` and
 * `content_graph_staging`, because deletion propagation depends on it.
 * It is deliberately NOT required by `content_graph` itself: the
 * projection, packaging and query surfaces work fine on a site that never
 * deletes anything, and forcing a contrib dependency on every consumer to
 * serve promotion is the wrong trade.
 *
 * So every method here degrades safely when Trash is absent. Not to
 * support a "without Trash" deletion mode, which does not exist, but
 * because `content_graph` alone is a legitimate installation.
 */
final class TrashBridge {

  /**
   * The base field Trash adds to the entity types it is enabled for.
   *
   * Trash marks it internal, meaning not part of its public API. Reading
   * and writing it anyway is deliberate: it is the actual state, and there
   * is no public accessor that preserves the source site's timestamp. The
   * risk is that a future Trash release moves the storage without
   * considering this use, which TrashIntegrationTest guards against by
   * asserting the field is still here and still Trash's.
   */
  public const DELETED_FIELD = 'deleted';

  public function __construct(
    private readonly ContainerInterface $container,
  ) {
  }

  /**
   * Whether Trash manages deletion state for this entity.
   *
   * Tests the field, which is scoped to the entity type: Trash adds
   * `deleted` from `hook_entity_base_field_info()`, so every bundle of an
   * enabled type carries it, and its storage handler filters on the column
   * for the whole type regardless of bundle.
   *
   * Deliberately **not** narrowed by bundle, even though `trash.settings`
   * can list bundles and `TrashStorageTrait::delete()` honours that list.
   * The bundle list decides whether a *local* delete soft-deletes or hard
   * deletes. It does not decide whether an entity is currently in the bin,
   * and conflating the two breaks the case it looks like it fixes: an
   * entity trashed while its bundle was enabled stays trashed after the
   * bundle is dropped from the settings, and reporting it as live then
   * makes the projection lie and leaves an incoming restore unhonoured.
   *
   * Trash draws the same line. `Trash::restoreEntity()` checks the entity
   * type only, with the comment "so restore still works after a bundle is
   * dropped from trash.settings".
   */
  public function managesDeletion(EntityInterface $entity): bool {
    if (!$entity instanceof FieldableEntityInterface) {
      return FALSE;
    }
    return $entity->getFieldDefinition(self::DELETED_FIELD)
      ?->getFieldStorageDefinition()
        ->getProvider() === 'trash';
  }

  /**
   * Reads the deletion timestamp a package carries, if it carries one.
   *
   * Works off the serialized payload rather than an entity, because both
   * the planner and the applier have to answer "was this deleted at the
   * source" before there is anything on this site to ask.
   *
   * @param array<string, mixed> $payload
   *   The serialized entity payload.
   *
   * @return int|null
   *   The source site's deletion time, or NULL when the packaged entity
   *   was not in the trash.
   */
  public function packagedDeletionTime(array $payload): ?int {
    $value = $payload['fields'][self::DELETED_FIELD]['values'][0]['value'] ?? NULL;
    if (!is_int($value) && !is_string($value)) {
      return NULL;
    }
    return (int) $value > 0 ? (int) $value : NULL;
  }

  /**
   * Whether this entity is currently in the trash.
   */
  public function isTrashed(EntityInterface $entity): bool {
    return $this->managesDeletion($entity)
      && $entity instanceof FieldableEntityInterface
      && !$entity->get(self::DELETED_FIELD)->isEmpty();
  }

  /**
   * The langcodes of the translations that carry a deletion time.
   *
   * Trash 3.1 trashes per translation, and passes the affected langcodes
   * to its handlers and hooks as a required argument. Older versions take
   * only the entity, and PHP ignores the extra argument there, so passing
   * these is correct for both.
   *
   * @return list<string>
   *   The trashed langcodes; empty when Trash does not manage the entity.
   */
  public function trashedLangcodes(EntityInterface $entity): array {
    if (!$this->managesDeletion($entity) || !$entity instanceof ContentEntityInterface) {
      return [];
    }

    $langcodes = [];
    foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
      if (!$entity->getTranslation($langcode)->get(self::DELETED_FIELD)->isEmpty()) {
        $langcodes[] = $langcode;
      }
    }

    return $langcodes;
  }

  /**
   * Runs a callback with Trash's query alteration switched off.
   *
   * Trash's storage handler adds `WHERE deleted IS NULL` to every query,
   * so a trashed entity is invisible to an ordinary load. That is the
   * right default for a site and the wrong one whenever content_graph
   * needs to see what the target actually holds. Trash exposes
   * `executeInTrashContext('ignore', ...)` for exactly this, so nothing
   * here reimplements or defeats its query alteration; it asks Trash to
   * stand aside for one call.
   *
   * @param callable $callback
   *   The work to perform.
   *
   * @return mixed
   *   Whatever the callback returned.
   */
  public function executeIgnoringTrash(callable $callback): mixed {
    $manager = $this->manager();
    return $manager === NULL
      ? $callback()
      : $manager->executeInTrashContext('ignore', $callback);
  }

  /**
   * Returns Trash's handler for an entity type, if there is one.
   *
   * The handler is Trash's own extension point around a soft delete or a
   * restore: the default one skips Pathauto and cleans up the path aliases
   * and menu links that core would have removed on a hard delete. Applying
   * a promoted trash state without it would leave the target observably
   * different from a locally trashed entity.
   *
   * NULL when Trash is absent, or when no handler is registered yet for
   * the type — which happens when Trash was enabled for it in the current
   * request, before the container was rebuilt.
   *
   * @return \Drupal\trash\Handler\TrashHandlerInterface|null
   *   The handler, or NULL.
   */
  public function handlerFor(string $entityTypeId): ?object {
    return $this->manager()?->getHandler($entityTypeId);
  }

  /**
   * Returns Trash's manager, or NULL when Trash is not installed.
   *
   * Resolved from the container rather than injected, because a service
   * argument referencing a module that may not exist cannot be optional
   * in the definition without the container failing to compile.
   *
   * @return \Drupal\trash\TrashManagerInterface|null
   *   The manager, or NULL.
   */
  private function manager(): ?object {
    if (!$this->container->has('trash.manager')) {
      return NULL;
    }
    $manager = $this->container->get('trash.manager');
    return method_exists($manager, 'executeInTrashContext') ? $manager : NULL;
  }

}
