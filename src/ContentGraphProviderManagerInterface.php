<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Component\Plugin\Discovery\CachedDiscoveryInterface;
use Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface;
use Drupal\Core\Entity\EntityInterface;

/**
 * Defines the content graph provider manager contract.
 */
interface ContentGraphProviderManagerInterface extends CachedDiscoveryInterface {

  /**
   * Returns provider instances sorted by priority.
   *
   * Higher priority providers are evaluated before lower priority providers.
   *
   * @return \Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface[]
   *   The sorted content graph providers.
   */
  public function getSortedProviders(): array;

  /**
   * Returns provider plugin definitions sorted by priority.
   *
   * @return array[]
   *   Provider plugin definitions keyed by plugin ID, in the same order as
   *   getSortedProviders().
   */
  public function getSortedDefinitions(): array;

  /**
   * Returns the highest-priority provider that supports the given entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to resolve a provider for.
   *
   * @return \Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface|null
   *   The matching provider, or NULL when no provider claims the entity.
   */
  public function getProviderForEntity(EntityInterface $entity): ?ContentGraphProviderInterface;

}
