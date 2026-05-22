<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Writes a fully-assembled promotion package to disk.
 *
 * Writers are responsible for atomicity: a half-written package must never
 * appear at the destination path. checksums.json must include every other
 * file in the archive so an importer can fail closed on tampering.
 */
interface PackageWriterInterface {

  /**
   * Writes a promotion package atomically to $outputPath.
   *
   * @param string $outputPath
   *   Absolute filesystem path for the final package archive.
   * @param array $manifest
   *   Manifest payload, written as manifest.json at the archive root.
   * @param array $graph
   *   Graph payload, written as graph.json at the archive root.
   * @param array<string, array> $entities
   *   Map of package-relative path (e.g. entities/node/{uuid}.json) to
   *   entity payload array.
   * @param array<int, \Drupal\content_graph\Package\Asset> $assets
   *   Asset records whose bytes are streamed into the archive at
   *   assets/sha256/{hash}.
   */
  public function write(
    string $outputPath,
    array $manifest,
    array $graph,
    array $entities,
    array $assets,
  ): void;

}
