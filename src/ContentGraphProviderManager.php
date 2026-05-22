<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Discovers content graph provider plugins.
 */
final class ContentGraphProviderManager extends DefaultPluginManager implements ContentGraphProviderManagerInterface {

  /**
   * Constructs a content graph provider manager.
   *
   * @param \Traversable $namespaces
   *   The available extension namespaces.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The plugin cache backend.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/ContentGraphProvider',
      $namespaces,
      $module_handler,
      ContentGraphProviderInterface::class,
      ContentGraphProvider::class,
    );
    $this->alterInfo('content_graph_provider_info');
    $this->setCacheBackend($cache_backend, 'content_graph_provider_plugins');
  }

  /**
   * Returns provider instances sorted by priority.
   *
   * @return \Drupal\content_graph\Plugin\ContentGraphProvider\ContentGraphProviderInterface[]
   *   The sorted content graph providers.
   */
  public function getSortedProviders(): array {
    $providers = [];
    foreach (array_keys($this->getSortedDefinitions()) as $plugin_id) {
      $providers[] = $this->createInstance($plugin_id);
    }
    return $providers;
  }

  /**
   * {@inheritdoc}
   */
  public function getSortedDefinitions(): array {
    $definitions = $this->getDefinitions();
    uasort(
      $definitions,
      static fn (array $a, array $b): int => [
        (int) ($b['priority'] ?? 0),
        $a['id'],
      ] <=> [
        (int) ($a['priority'] ?? 0),
        $b['id'],
      ]
    );
    return $definitions;
  }

  /**
   * {@inheritdoc}
   */
  public function getProviderForEntity(EntityInterface $entity): ?ContentGraphProviderInterface {
    foreach ($this->getSortedProviders() as $provider) {
      if ($provider->supports($entity)) {
        return $provider;
      }
    }
    return NULL;
  }

}
