<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\Package\PackageReaderInterface;

/**
 * Streams one file asset's bytes from a package onto the target filesystem.
 *
 * Pairs with EntityApplier for File entities: AssetApplier handles the
 * binary bytes, EntityApplier writes the File entity row that points at
 * them. The orchestrator calls AssetApplier before the File entity
 * applies so the entity's uri references existing bytes on save.
 *
 * Content-addressed dedup: if the target filesystem already holds bytes
 * with the same SHA-256 at the resolved uri, the extract is skipped.
 * Identical re-imports never re-write disk.
 */
interface AssetApplierInterface {

  /**
   * Applies the bytes for one packaged File entity.
   *
   * @param string $fileUuid
   *   The File entity's UUID — used to look up the asset row in the
   *   manifest.
   * @param array{schema: string, assets: list<array<string, mixed>>}|null $assetsManifest
   *   The package's assets.json contents. NULL or empty means the
   *   package has no file assets; the applier returns a no-op failure
   *   for the requested uuid in that case.
   * @param \Drupal\content_graph\Package\PackageReaderInterface $reader
   *   The open package reader. Caller owns its lifecycle.
   */
  public function apply(
    string $fileUuid,
    ?array $assetsManifest,
    PackageReaderInterface $reader,
  ): AssetApplyResult;

}
