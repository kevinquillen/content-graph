<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Orchestrates promotion package creation end to end.
 *
 * Given a set of root entities, the builder walks the dependency closure,
 * serializes each entity through its provider plugin, collects asset
 * bytes, assembles the manifest + graph + checksums, and hands a zip
 * writer the final structure.
 */
interface ContentPackageBuilderInterface {

  /**
   * Builds a promotion package.
   *
   * @param array<int, array{entity_type: string, uuid: string}> $roots
   *   The operator-chosen root selectors.
   * @param string $outputPath
   *   Absolute filesystem path for the resulting zip.
   * @param string|null $operatorUuid
   *   UUID of the user invoking the build, for manifest attribution.
   * @param array{
   *   include_private?: bool,
   *   source_base_url?: string|null,
   * } $options
   *   Build options. `include_private` opts into private:// asset bytes.
   *   `source_base_url` is recorded on the manifest for audit display.
   *
   * @return array{
   *   package_uuid: string,
   *   output_path: string,
   *   counts: array{entities: int, edges: int, assets: int},
   *   warnings: list<string>,
   *   skipped: list<array{entity_type: string, uuid: string, reason: string}>,
   * }
   *   A build report.
   */
  public function build(
    array $roots,
    string $outputPath,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array;

  /**
   * Assembles the manifest and report without writing a zip.
   *
   * Useful for dry runs and operator inspection: same closure walk, provider
   * serialization, asset collection, and structural-requires evaluation as
   * build(), but the writer is never invoked.
   *
   * @param array<int, array{entity_type: string, uuid: string}> $roots
   * @param string|null $operatorUuid
   * @param array{
   *   include_private?: bool,
   *   source_base_url?: string|null,
   * } $options
   *
   * @return array{
   *   manifest: array,
   *   report: array{
   *     package_uuid: string,
   *     counts: array{entities: int, edges: int, assets: int},
   *     warnings: list<string>,
   *     skipped: list<array{entity_type: string, uuid: string, reason: string}>,
   *   },
   * }
   */
  public function preview(
    array $roots,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array;

}
