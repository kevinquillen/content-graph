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

  /**
   * Serializes an entity into the payload that ships inside a package.
   *
   * The default implementation delegates to the generic
   * ContentEntitySerializer. Per-entity-type providers should override this
   * when they need to strip sensitive fields, preserve structural metadata
   * (e.g. paragraph parent pointers), or otherwise diverge from the generic
   * payload shape. Returning an empty array signals that the entity should
   * be skipped in the package.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being packaged.
   *
   * @return array
   *   The package payload; structure matches
   *   ContentEntitySerializerInterface::serialize().
   */
  public function serializeForPackage(EntityInterface $entity): array;

}
