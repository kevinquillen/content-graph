<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Produces the `requires` block that the importer uses for preflight.
 *
 * The block enumerates every structural surface a package depends on so the
 * target site can refuse import upfront when its config drifts from source
 * — instead of failing partway through with cryptic Drupal errors.
 */
interface StructuralDependencyCollectorInterface {

  /**
   * Collects the requires block for a set of entities.
   *
   * @param iterable<\Drupal\Core\Entity\ContentEntityInterface> $entities
   *   The entities that will be serialized into the package. Typically the
   *   loaded form of the graph closure.
   *
   * @return array{
   *   modules: list<string>,
   *   bundles: list<array{entity_type: string, bundle: string}>,
   *   fields: list<array{entity_type: string, bundle: string, field: string, type: string}>,
   * }
   *   Modules and tuples sorted deterministically for stable manifests.
   */
  public function collect(iterable $entities): array;

}
