<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\Core\Entity\EntityInterface;

/**
 * Defines an entity graph provider plugin.
 */
interface ContentGraphProviderInterface {

  /**
   * Determines whether this provider can process an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to inspect.
   *
   * @return bool
   *   TRUE if this provider can normalize and discover edges for the entity.
   */
  public function supports(EntityInterface $entity): bool;

  /**
   * Normalizes provider-specific entity payload values.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being indexed.
   *
   * @return array
   *   A deterministic normalized payload fragment.
   */
  public function normalize(EntityInterface $entity): array;

  /**
   * Discovers outgoing graph edges for an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being indexed.
   *
   * @return array
   *   Edge arrays ready to insert into content_graph_edge, excluding
   *   created_at.
   */
  public function discoverEdges(EntityInterface $entity): array;

}
