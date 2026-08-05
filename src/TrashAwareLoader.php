<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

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
 * How Trash is asked to stand aside, and how this behaves on a site
 * without Trash, is TrashBridge's concern.
 */
final class TrashAwareLoader {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TrashBridge $trash,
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

    $entities = $this->trash->executeIgnoringTrash($load);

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

}
