<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Stateful streaming writer for promotion packages.
 *
 * Lifecycle:
 *   open()
 *   -> writeGraph() (once)
 *   -> writeEntity() / writeAsset() (any order, any number)
 *   -> writeManifest() (once, last; depends on aggregated counts)
 *   -> close()                              # atomic rename onto destination
 * On error the caller must invoke abort() to clean up the partial file.
 *
 * Streaming is mandatory at package scales above a few thousand entities:
 * buffering every payload before a single write() call forces hundreds of
 * megabytes of JSON to live in memory simultaneously. This interface lets
 * the orchestrator stream one entity at a time through the writer and
 * discard each payload immediately after it lands in the archive.
 */
interface PackageWriterInterface {

  /**
   * Opens a new package for writing.
   *
   * Implementations write to a temporary file alongside the final path so a
   * crashed or aborted run never leaves a half-valid archive at $outputPath.
   *
   * @throws \RuntimeException
   *   When the underlying archive cannot be opened.
   */
  public function open(string $outputPath): void;

  /**
   * Writes graph.json. Must be called exactly once.
   */
  public function writeGraph(array $graph): void;

  /**
   * Writes assets.json mapping File entity UUIDs to asset bytes.
   *
   * Optional: packages with no file assets do not need to call this.
   * When called, must be invoked exactly once before close().
   *
   * @param array{schema: string, assets: list<array{file_uuid: string, sha256: string, size: int, mime: string, filename: string, uri: string}>} $assetsManifest
   *   The assets manifest mapping File UUIDs to packaged asset bytes.
   */
  public function writeAssetsManifest(array $assetsManifest): void;

  /**
   * Writes one entity payload to the archive.
   *
   * @param string $packagePath
   *   Package-relative path, e.g. entities/node/{uuid}.json.
   * @param array $payload
   *   The payload produced by the serializer.
   */
  public function writeEntity(string $packagePath, array $payload): void;

  /**
   * Streams one asset's bytes into the archive from disk.
   *
   * The asset's pre-computed sha256 is reused for checksums.json rather
   * than rehashing the bytes a second time.
   */
  public function writeAsset(Asset $asset): void;

  /**
   * Writes manifest.json.
   *
   * Must be called exactly once, after all entity and asset writes so
   * the manifest's counts/warnings can reflect them.
   */
  public function writeManifest(array $manifest): void;

  /**
   * Finalizes the package.
   *
   * Writes checksums.json, closes the archive, and atomically renames
   * the temp file onto the destination.
   *
   * @throws \RuntimeException
   *   When the archive cannot be finalized.
   */
  public function close(): void;

  /**
   * Aborts a partially-written package.
   *
   * Safe to call after any failure. Deletes the temporary file if
   * present; never throws.
   */
  public function abort(): void;

}
