<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Mapping;

/**
 * Lookup index over CohesionToCanvasMapping config entities.
 *
 * The converter (Phase 2+) needs cheap per-instance lookups: given
 * a Cohesion componentId, return its mapping record. This registry
 * loads all mappings once and serves them from an in-process cache
 * keyed by cohesion_component_id.
 */
interface CohesionToCanvasMappingRegistryInterface {

  /**
   * Returns the mapping for one Cohesion componentId, or NULL when
   * no mapping is configured.
   */
  public function findByCohesionComponentId(string $cohesionComponentId): ?CohesionToCanvasMappingInterface;

  /**
   * Returns every configured mapping, indexed by cohesion_component_id.
   *
   * Used by the inventory + verification commands to enumerate the
   * mapping coverage.
   *
   * @return array<string, CohesionToCanvasMappingInterface>
   */
  public function all(): array;

  /**
   * Reports the Cohesion componentIds that have NO mapping configured.
   *
   * Compares the supplied list of referenced ids (from
   * `drush content-graph:inventory --builder=site_studio` or the
   * graph projection) against the registry's set; returns the
   * difference. The converter uses this to refuse conversion when
   * unmapped components are present, or to log "skip" warnings per
   * the `--unmapped` flag.
   *
   * @param list<string> $referencedIds
   * @return list<string>
   */
  public function missingFor(array $referencedIds): array;

}
