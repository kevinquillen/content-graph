<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Component\Plugin\Discovery\CachedDiscoveryInterface;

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

}
