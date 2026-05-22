<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityInterface;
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
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function match(string $entityType, string $uuid, array $payload = []): ?EntityInterface {
    if ($uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($entityType);
    $matches = $storage->loadByProperties(['uuid' => $uuid]);
    $entity = reset($matches);
    return $entity instanceof EntityInterface ? $entity : NULL;
  }

}
