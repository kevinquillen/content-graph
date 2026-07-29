<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Stateful reader for promotion package archives.
 *
 * Lifecycle:
 *   open($path)
 *   -> getManifest() / getGraph() / getChecksums()
 *      iterateEntities() / iterateAssetPaths() / readAssetTo()
 *   -> close()
 * Always pair open() with close(); abort paths must close in a finally.
 *
 * The reader returns parsed structures and raw entry paths but does not
 * make access or correctness judgements — that is the validator's job.
 * Keep this layer thin so a future "trusted package" mode can skip
 * validation cheaply.
 */
interface PackageReaderInterface {

  /**
   * Opens a package archive for reading.
   *
   * @throws \RuntimeException
   *   When the archive cannot be opened or is structurally invalid.
   */
  public function open(string $path): void;

  /**
   * Closes the archive. Safe to call multiple times.
   */
  public function close(): void;

  /**
   * Returns the parsed manifest.json contents.
   *
   * @return array
   *   The decoded manifest.json structure.
   *
   * @throws \RuntimeException
   *   When manifest.json is missing or unreadable.
   */
  public function getManifest(): array;

  /**
   * Returns the parsed graph.json contents.
   */
  public function getGraph(): array;

  /**
   * Returns the parsed checksums.json contents.
   */
  public function getChecksums(): array;

  /**
   * Returns the parsed assets.json contents, or NULL when absent.
   *
   * Packages with no file assets may omit assets.json entirely. Callers
   * should treat NULL as "no assets" rather than as an error.
   *
   * @return array{schema: string, assets: list<array<string, mixed>>}|null
   *   The decoded assets.json structure, or NULL when absent.
   */
  public function getAssetsManifest(): ?array;

  /**
   * Iterates entity payloads in the package.
   *
   * Yields one entry per `entities/{entity_type}/{uuid}.json`. Memory is
   * bounded to one parsed payload at a time so a 50k-entity package can
   * be planned without buffering the full set.
   *
   * @return \Generator<int, array{path: string, payload: array}>
   *   Yields one entry per packaged entity payload.
   */
  public function iterateEntities(): \Generator;

  /**
   * Returns every asset path (`assets/sha256/{hash}`) in the archive.
   *
   * @return list<string>
   *   Every asset entry path in the archive.
   */
  public function listAssetPaths(): array;

  /**
   * Returns every entry name in the archive (for validator path scans).
   *
   * @return list<string>
   *   Every entry name in the archive.
   */
  public function listEntries(): array;

  /**
   * Returns per-entry size stats from the archive's central directory.
   *
   * Read directly from the zip's metadata — does NOT decompress any
   * entries. Used by the validator to enforce zip-bomb defenses
   * (compression ratio, total file count) before any extraction
   * happens.
   *
   * @return array<string, array{compressed: int, uncompressed: int}>
   *   Keyed by entry name.
   */
  public function listEntryStats(): array;

  /**
   * Extracts a single asset to a destination path on disk.
   *
   * @param string $packagePath
   *   Asset entry path inside the archive (e.g. assets/sha256/abc...).
   * @param string $destinationPath
   *   Absolute filesystem path to write the bytes to. The destination
   *   directory must exist and be writable.
   *
   * @return bool
   *   TRUE on success, FALSE when the asset is not present.
   */
  public function extractAssetTo(string $packagePath, string $destinationPath): bool;

  /**
   * Opens a stream for reading an asset's bytes.
   *
   * @return resource|false
   *   A stream resource the caller must close, or FALSE when the asset
   *   is not present.
   */
  public function openAssetStream(string $packagePath);

}
