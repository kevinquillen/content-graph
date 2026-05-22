<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Assembles manifest.json for a promotion package.
 *
 * The manifest is the package's table of contents and trust boundary: it
 * names the source site, the package's schema, the structural surfaces the
 * target must already have (the requires block), and counts that the
 * importer cross-checks against the on-disk graph/entities/assets.
 */
interface PackageManifestBuilderInterface {

  public const SCHEMA = 'drupal-content-graph-package/v1';

  /**
   * Builds a manifest array ready for JSON encoding.
   *
   * @param string $packageUuid
   *   UUID assigned to this package run; caller generates.
   * @param array<int, array{entity_type: string, uuid: string}> $roots
   *   Root selectors the operator chose when invoking the export.
   * @param array{modules: list<string>, bundles: list<array>, fields: list<array>} $requires
   *   Structural requirements as produced by the dependency collector.
   * @param int $entityCount
   *   Number of entity payloads written under entities/.
   * @param int $edgeCount
   *   Number of edges captured in graph.json.
   * @param int $assetCount
   *   Number of distinct asset bytes written under assets/sha256/.
   * @param int $createdTimestamp
   *   Unix timestamp for the manifest's created field.
   * @param string|null $createdByUuid
   *   UUID of the user who triggered the export, when known.
   * @param string $sourceSiteUuid
   *   The source site's UUID (system.site.uuid), so the importer can refuse
   *   accidentally-self-imported packages or audit cross-site movement.
   * @param string|null $sourceBaseUrl
   *   Optional base URL for the source site (audit and reporting only).
   * @param list<string> $warnings
   *   Warnings the importer should surface during preflight.
   *
   * @return array
   *   The manifest array.
   */
  public function build(
    string $packageUuid,
    array $roots,
    array $requires,
    int $entityCount,
    int $edgeCount,
    int $assetCount,
    int $createdTimestamp,
    ?string $createdByUuid,
    string $sourceSiteUuid,
    ?string $sourceBaseUrl,
    array $warnings,
  ): array;

}
