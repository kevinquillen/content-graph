<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Convert;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Production version resolver — reads Canvas Component configs.
 *
 * Canvas stores the active component_version hash on the
 * `component` config entity at
 * `versioned_properties.active.id` (also occasionally surfaced as
 * `.version` or `.hash` in some Canvas versions; we try each key
 * to be defensive).
 *
 * Results are cached per-component-id within a process to avoid
 * re-loading the same Component config N times during a single
 * conversion batch.
 */
final class ComponentVersionResolver implements ComponentVersionResolverInterface {

  /**
   * @var array<string, string|null>
   */
  private array $cache = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getActiveVersion(string $canvasComponentId): ?string {
    if (array_key_exists($canvasComponentId, $this->cache)) {
      return $this->cache[$canvasComponentId];
    }
    if (!$this->entityTypeManager->hasDefinition('component')) {
      return $this->cache[$canvasComponentId] = NULL;
    }
    $component = $this->entityTypeManager->getStorage('component')->load($canvasComponentId);
    if ($component === NULL || !method_exists($component, 'toArray')) {
      return $this->cache[$canvasComponentId] = NULL;
    }
    $arr = $component->toArray();
    $active = $arr['versioned_properties']['active'] ?? NULL;
    if (!is_array($active)) {
      return $this->cache[$canvasComponentId] = NULL;
    }
    foreach (['id', 'version', 'hash'] as $key) {
      $candidate = $active[$key] ?? NULL;
      if (is_string($candidate) && $candidate !== '') {
        return $this->cache[$canvasComponentId] = $candidate;
      }
    }
    return $this->cache[$canvasComponentId] = NULL;
  }

}
