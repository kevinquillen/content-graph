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

  /**
   * Optional progress callback signature.
   *
   * Implementations are called once per entity processed by the streaming
   * loop. $total is provided when the builder knows it upfront (always for
   * root and bulk modes, per-chunk for chunked mode) and NULL when it can't.
   * $row carries the closure row (entity_type, uuid, bundle, label) so a
   * verbose CLI can name the entity being processed; pass NULL to ignore.
   *
   * @psalm-type ProgressCallback callable(int $processed, int|null $total, array|null $row): void
   */
  public function build(
    array $roots,
    string $outputPath,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array;

  /**
   * Assembles the manifest and report without writing a zip.
   *
   * Useful for dry runs and operator inspection: same closure walk, provider
   * serialization, asset collection, and structural-requires evaluation as
   * build(), but the writer is never invoked.
   *
   * @param array<int, array{entity_type: string, uuid: string}> $roots
   *   The operator-chosen root selectors.
   * @param string|null $operatorUuid
   *   UUID of the user invoking the build, for manifest attribution.
   * @param array{include_private?: bool, source_base_url?: string|null} $options
   *   Build options; include_private opts into private:// asset bytes.
   *
   * @return array{
   *   manifest: array,
   *   report: array{
   *     package_uuid: string,
   *     counts: array{entities: int, edges: int, assets: int},
   *     warnings: list<string>,
   *     skipped: list<array{
   *       entity_type: string,
   *       uuid: string,
   *       reason: string,
   *     }>,
   *   },
   *   }
   *   The manifest and report without per-entity payloads.
   */
  public function preview(
    array $roots,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array;

  /**
   * Builds a package from every indexed entity, optionally filtered by type.
   *
   * Bypasses dependency closure traversal and streams directly from the
   * graph projection. Use when the operator wants the whole graph or every
   * entity of selected types, instead of a closure from explicit roots.
   *
   * @param string $outputPath
   *   Absolute filesystem path for the resulting zip.
   * @param list<string>|null $entityTypes
   *   Restrict to these entity type IDs, or NULL for everything indexed.
   * @param string|null $operatorUuid
   *   UUID of the user invoking the build, for manifest attribution.
   * @param array{include_private?: bool, source_base_url?: string|null} $options
   *   Build options; see build().
   * @param callable|null $progress
   *   Optional progress callback invoked per processed entity.
   *
   * @return array
   *   Build report, same shape as build().
   */
  public function buildBulk(
    string $outputPath,
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array;

  /**
   * Dry-runs a bulk build without writing the zip.
   *
   * Bulk preview deliberately omits the per-entity payloads from its return
   * value — at 100k entities the JSON would be unusable — and surfaces
   * only the manifest plus report. To inspect payloads, build a real
   * package and unzip it.
   *
   * @return array{manifest: array, report: array}
   *   The manifest and report, omitting per-entity payloads.
   */
  public function previewBulk(
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array;

  /**
   * Builds a bulk export as a sequence of chunked packages.
   *
   * Each chunk is a fully self-describing package (manifest, graph slice,
   * entities, assets, checksums). Importers process chunks independently,
   * so a failure on chunk N does not invalidate chunks 1..N-1; the
   * operator can rerun just chunk N.
   *
   * Recommended over a single archive when the total entity count would
   * approach ZipPackageWriter::MAX_ENTRIES_PER_ARCHIVE or when import
   * resumability matters more than a single-file artifact.
   *
   * @param string $outputDir
   *   Directory to write `pkg-0001.zip`, `pkg-0002.zip`, ... into.
   *   Must exist and be writable. Existing pkg-*.zip files are not
   *   overwritten unless the operator removes them first.
   * @param int $chunkSize
   *   Maximum entities per chunk. Asset count per chunk floats with
   *   whichever file entities land in that chunk.
   * @param list<string>|null $entityTypes
   *   Restrict to these entity types, or NULL for the whole graph.
   * @param string|null $operatorUuid
   *   UUID of the user invoking the build, for manifest attribution.
   * @param array{include_private?: bool, source_base_url?: string|null} $options
   *   Build options; see build().
   * @param callable|null $progress
   *   Optional progress callback invoked per processed entity.
   *
   * @return array{
   *   chunks: list<array{
   *     output_path: string,
   *     package_uuid: string,
   *     counts: array{entities: int, edges: int, assets: int},
   *     warnings: list<string>,
   *     skipped: list<array{
   *       entity_type: string,
   *       uuid: string,
   *       reason: string,
   *     }>,
   *   }>,
   *   totals: array{
   *     entities: int,
   *     edges: int,
   *     assets: int,
   *     warnings: int,
   *     skipped: int,
   *   },
   *   }
   */
  public function buildChunked(
    string $outputDir,
    int $chunkSize,
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array;

}
