<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;

/**
 * Defines the graph indexer contract.
 */
interface GraphIndexerInterface {

  /**
   * Determines whether an entity can be indexed.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The Drupal entity to test.
   *
   * @return bool
   *   TRUE when a provider supports the entity, otherwise FALSE.
   */
  public function supports(EntityInterface $entity): bool;

  /**
   * Indexes one entity revision.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity object, representing either a default revision or a specific
   *   loaded revision.
   */
  public function indexEntity(EntityInterface $entity): void;

  /**
   * Indexes known revisions for an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The default entity used to locate revision storage.
   *
   * @return int
   *   The number of revisions indexed.
   */
  public function indexKnownRevisions(EntityInterface $entity): int;

  /**
   * Deletes an entity from active graph traversal.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $uuid
   *   The entity UUID.
   */
  public function deleteEntity(string $entity_type, string $uuid): void;

}
