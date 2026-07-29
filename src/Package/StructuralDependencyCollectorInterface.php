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
   * Convenience wrapper around reset()/addEntity()/finalize() for callers
   * that already hold the full entity list. Streaming callers should use
   * the incremental API instead to avoid holding every entity in memory
   * simultaneously.
   *
   * @param iterable<\Drupal\Core\Entity\ContentEntityInterface> $entities
   *   The entities to fold into the requires block.
   *
   * @return array{
   *   modules: list<string>,
   *   bundles: list<array{entity_type: string, bundle: string}>,
   *   fields: list<array{
   *     entity_type: string,
   *     bundle: string,
   *     field: string,
   *     type: string,
   *   }>,
   *   }
   *   Modules and tuples sorted deterministically for stable manifests.
   */
  public function collect(iterable $entities): array;

  /**
   * Clears any accumulated state, preparing for a new collection.
   *
   * Must be called before the first addEntity() of each package, including
   * between chunks of a chunked export.
   */
  public function reset(): void;

  /**
   * Adds one entity to the current accumulation.
   *
   * Safe to call repeatedly during a streaming entity walk. The collector
   * retains only the structural surfaces (entity type, bundle, field names
   * + types), not the entity itself, so memory stays bounded by the source
   * site's schema regardless of entity count.
   */
  public function addEntity(ContentEntityInterface $entity): void;

  /**
   * Finalizes the accumulation into a requires block.
   *
   * Does not reset state; callers may inspect or re-finalize until reset()
   * is called explicitly.
   *
   * @return array{
   *   modules: list<string>,
   *   bundles: list<array{entity_type: string, bundle: string}>,
   *   fields: list<array{
   *     entity_type: string,
   *     bundle: string,
   *     field: string,
   *     type: string,
   *   }>,
   *   }
   */
  public function finalize(): array;

}
