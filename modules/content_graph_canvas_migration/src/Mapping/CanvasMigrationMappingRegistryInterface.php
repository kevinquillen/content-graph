<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Mapping;

/**
 * Lookup index over CanvasMigrationMapping config entities.
 *
 * The converter needs cheap per-instance lookups: given a source
 * builder + a source type id, return the mapping record. This
 * registry loads all mappings once and serves them from an
 * in-process cache keyed by the `(source_builder, source_type_id)`
 * composite. Two builders can declare mappings for identically-
 * named types (e.g. both Cohesion and Paragraphs could have a
 * type called `hero`) without collision.
 */
interface CanvasMigrationMappingRegistryInterface {

  /**
   * Returns the mapping for one source-builder + source-type pair,
   * or NULL when no mapping is configured.
   */
  public function findBySource(string $sourceBuilder, string $sourceTypeId): ?CanvasMigrationMappingInterface;

  /**
   * Returns every configured mapping for one source builder.
   *
   * Used by per-builder inventory + verification — e.g. "show me
   * every mapping that applies to Cohesion sources."
   *
   * @return array<string, CanvasMigrationMappingInterface>
   *   Keyed by source_type_id within the requested builder.
   */
  public function allFor(string $sourceBuilder): array;

  /**
   * Reports the source-type ids for one builder that have NO mapping.
   *
   * Compares `$referencedIds` against the registry's set for the
   * requested builder; returns the difference. The converter uses
   * this to refuse conversion when unmapped components are present,
   * or to log "skip" warnings per the `--unmapped` flag.
   *
   * @param list<string> $referencedIds
   * @return list<string>
   */
  public function missingFor(string $sourceBuilder, array $referencedIds): array;

}
