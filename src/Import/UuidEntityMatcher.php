<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * UUID-only entity matcher.
 *
 * The packaging pipeline emits UUIDs as the portable identity for every
 * entity reference, so UUID-based matching is correct and sufficient as
 * the V1 default. Per-entity-type extensions (e.g. matching users by
 * mail when their UUID is absent on the target) plug in by overriding
 * the content_graph.import.entity_matcher service.
 */
final readonly class UuidEntityMatcher implements EntityMatcherInterface {

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private TrashAwareLoader $loader,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function match(string $entityType, string $uuid, array $payload = []): ?EntityInterface {
    if ($uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }
    // Trashed entities count as present. They still hold their ID, so
    // reporting "not found" would make the planner plan a Create that
    // then collides with the row sitting in the trash.
    return $this->loader->loadByUuid($entityType, $uuid);
  }

}
