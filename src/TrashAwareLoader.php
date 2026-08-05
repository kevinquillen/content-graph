<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Loads entities by uuid, including ones sitting in the trash.
 *
 * The Trash module implements soft deletion as a `deleted` timestamp base
 * field, and its storage handler adds `WHERE deleted IS NULL` to every
 * query. So a trashed entity is invisible to `loadByProperties()`, which
 * is the right default for a site and the wrong one for us.
 *
 * Two decisions here depend on seeing trashed entities:
 *
 * - The matcher asks "does the target already have this uuid". Answering
 *   "no" for something that is merely trashed makes the planner plan a
 *   Create, which then collides with the ID the trashed row still holds.
 * - The API's access filter resolves projection rows to live entities.
 *   A trashed entity that cannot be resolved is reported as redacted,
 *   which is misleading: it exists and the caller may well be allowed to
 *   see that it was trashed.
 *
 * Trash exposes `executeInTrashContext('ignore', ...)` for exactly this,
 * so nothing here reimplements or bypasses its query alteration; it asks
 * Trash to stand aside for one call.
 *
 * Trash is required by the promotion modules, `content_graph_remote` and
 * `content_graph_staging`, because deletion propagation depends on it and
 * a target without it would silently ignore deletions. It is deliberately
 * NOT required by `content_graph` itself: the projection, packaging and
 * query surfaces work fine on a site that never deletes anything, and
 * forcing a contrib dependency on every consumer to serve promotion is
 * the wrong trade.
 *
 * So this degrades to a plain pass-through when Trash is absent. Not to
 * support a "without Trash" deletion mode, which does not exist, but
 * because `content_graph` alone is a legitimate installation and the
 * matcher and access filter are used there too.
 */
final class TrashAwareLoader {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ContainerInterface $container,
  ) {
  }

  /**
   * Loads entities of one type by uuid, trashed ones included.
   *
   * @param string $entityTypeId
   *   The entity type to load from.
   * @param list<string> $uuids
   *   The uuids to resolve.
   *
   * @return array<string, \Drupal\Core\Entity\EntityInterface>
   *   Matching entities keyed by uuid. Missing uuids are simply absent.
   */
  public function loadByUuids(string $entityTypeId, array $uuids): array {
    if ($uuids === [] || !$this->entityTypeManager->hasDefinition($entityTypeId)) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $load = static fn (): array => $storage->loadByProperties(['uuid' => array_values($uuids)]);

    $entities = $this->withTrashIgnored($load);

    $keyed = [];
    foreach ($entities as $entity) {
      if ($entity instanceof EntityInterface) {
        $keyed[(string) $entity->uuid()] = $entity;
      }
    }
    return $keyed;
  }

  /**
   * Loads a single entity by uuid, trashed ones included.
   *
   * @param string $entityTypeId
   *   The entity type to load from.
   * @param string $uuid
   *   The uuid to resolve.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when no entity carries that uuid.
   */
  public function loadByUuid(string $entityTypeId, string $uuid): ?EntityInterface {
    if ($uuid === '') {
      return NULL;
    }
    return $this->loadByUuids($entityTypeId, [$uuid])[$uuid] ?? NULL;
  }

  /**
   * Runs a callback with Trash's query alteration switched off.
   *
   * @param callable $callback
   *   The work to perform.
   *
   * @return mixed
   *   Whatever the callback returned.
   */
  private function withTrashIgnored(callable $callback): mixed {
    $manager = $this->trashManager();
    return $manager === NULL
      ? $callback()
      : $manager->executeInTrashContext('ignore', $callback);
  }

  /**
   * Returns Trash's manager, or NULL when Trash is not installed.
   *
   * Resolved from the container rather than injected, because a service
   * argument referencing a module that may not exist cannot be optional
   * in the definition without the container failing to compile.
   */
  private function trashManager(): ?object {
    if (!$this->container->has('trash.manager')) {
      return NULL;
    }
    $manager = $this->container->get('trash.manager');
    return method_exists($manager, 'executeInTrashContext') ? $manager : NULL;
  }

}
