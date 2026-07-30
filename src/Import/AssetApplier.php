<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\Package\PackageChecksumInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;

/**
 * Default asset applier.
 *
 * Resolves the packaged URI as-is on the target filesystem and streams
 * the bytes from the package archive into place. The destination
 * directory is created if missing. Bytes already on disk that hash to
 * the same SHA-256 are not re-written.
 *
 * Bytes are re-hashed after extraction so a partial read (truncated
 * stream, disk full) cannot land a corrupt file with the right name.
 *
 * V1 limitations explicitly documented:
 *   - Cross-scheme transfer (source private://, target has no private
 *     wrapper) surfaces as a warning and a skip. The operator can
 *     configure a private path and re-run, or change the packaged
 *     uri before import.
 *   - The packaged URI is used verbatim; there is no "relocate all to
 *     public://imported/" mode. Add later if a real customer needs it.
 */
final readonly class AssetApplier implements AssetApplierInterface {

  private const STREAM_CHUNK_BYTES = 1048576;

  public function __construct(
    private FileSystemInterface $fileSystem,
    private StreamWrapperManagerInterface $streamWrapperManager,
    private PackageChecksumInterface $checksum,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function apply(
    string $fileUuid,
    ?array $assetsManifest,
    PackageReaderInterface $reader,
  ): AssetApplyResult {
    $row = $this->lookupAssetRow($fileUuid, $assetsManifest);
    if ($row === NULL) {
      return AssetApplyResult::failure(sprintf(
        'No assets.json row for file uuid %s; cannot transfer bytes.',
        $fileUuid,
      ));
    }

    $packagePath = 'assets/sha256/' . (string) $row['sha256'];
    $targetUri = (string) $row['uri'];

    if (!$this->schemeAvailable($targetUri)) {
      return AssetApplyResult::failure(sprintf(
        'Target site has no stream wrapper for %s; cannot land asset.',
        $targetUri,
      ), [sprintf('Configure the missing stream wrapper before re-running, or rewrite the packaged uri.')]);
    }

    if ($this->bytesAlreadyMatch($targetUri, (string) $row['sha256'])) {
      // Dedup path: no bytes written, nothing to roll back on a later
      // failure in the same apply run.
      return AssetApplyResult::success($targetUri, bytesWritten: FALSE);
    }

    $directory = $this->fileSystem->dirname($targetUri);
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY)) {
      return AssetApplyResult::failure(sprintf('Cannot prepare directory %s for asset write.', $directory));
    }

    // Extract to a sibling temp file then atomically rename onto the
    // destination. Sibling-of-destination keeps the rename atomic on
    // most filesystems (rename across filesystems falls back to copy
    // + unlink, which is slower but still correct).
    $tempReal = $this->resolveSiblingTempPath($targetUri);
    if ($tempReal === NULL) {
      return AssetApplyResult::failure(sprintf('Could not allocate a temporary path next to %s for asset extraction.', $targetUri));
    }

    $extracted = $reader->extractAssetTo($packagePath, $tempReal);
    if (!$extracted) {
      @unlink($tempReal);
      return AssetApplyResult::failure(sprintf('Package entry %s could not be extracted.', $packagePath));
    }

    $writtenHash = $this->checksum->hashFile($tempReal);
    if ($writtenHash === NULL || !hash_equals((string) $row['sha256'], $writtenHash)) {
      @unlink($tempReal);
      return AssetApplyResult::failure(sprintf(
        'Extracted asset %s hash does not match packaged sha256; bytes refused.',
        $fileUuid,
      ));
    }

    $targetReal = $this->resolveTargetRealPath($targetUri);
    if ($targetReal === NULL) {
      @unlink($tempReal);
      return AssetApplyResult::failure(sprintf('Could not resolve real-disk path for %s.', $targetUri));
    }

    if (!@rename($tempReal, $targetReal)) {
      @unlink($tempReal);
      return AssetApplyResult::failure(sprintf('Failed to rename asset into place at %s.', $targetUri));
    }

    // Newly-written bytes are reversible: track them so the orchestrator
    // can roll back on a later failure within the same apply run.
    return AssetApplyResult::success($targetUri, bytesWritten: TRUE);
  }

  /**
   * Returns a real-disk path next to where targetUri will land, or NULL.
   */
  private function resolveSiblingTempPath(string $targetUri): ?string {
    $directory = $this->fileSystem->dirname($targetUri);
    $directoryReal = $this->fileSystem->realpath($directory);
    if ($directoryReal === FALSE) {
      // Stream wrapper that does not expose a real path; fall back to
      // a path that uses the wrapper, accepting that rename may not be
      // strictly atomic on it.
      return $directory . '/.cg-import-' . bin2hex(random_bytes(6));
    }
    return rtrim($directoryReal, '/') . '/.cg-import-' . bin2hex(random_bytes(6));
  }

  /**
   * Returns the real-disk path the target uri resolves to (creating none).
   */
  private function resolveTargetRealPath(string $targetUri): ?string {
    $directory = $this->fileSystem->dirname($targetUri);
    $directoryReal = $this->fileSystem->realpath($directory);
    if ($directoryReal === FALSE) {
      // The uri may already be a plain absolute path with no stream
      // wrapper; treat it as a literal filesystem location.
      return $targetUri;
    }
    return rtrim($directoryReal, '/') . '/' . basename($targetUri);
  }

  /**
   * Finds the assets manifest row for a File entity UUID.
   *
   * @return array<string, mixed>|null
   *   The matching asset row, or NULL when no row references the UUID.
   */
  private function lookupAssetRow(string $fileUuid, ?array $assetsManifest): ?array {
    if ($assetsManifest === NULL) {
      return NULL;
    }
    foreach ($assetsManifest['assets'] ?? [] as $row) {
      if (($row['file_uuid'] ?? NULL) === $fileUuid) {
        return $row;
      }
    }
    return NULL;
  }

  /**
   * Returns whether the target site can resolve the uri's scheme.
   */
  private function schemeAvailable(string $uri): bool {
    $scheme = $this->streamWrapperManager->getScheme($uri);
    if ($scheme === FALSE || $scheme === '') {
      // Non-stream-wrapped (absolute) paths are accepted as-is.
      return TRUE;
    }
    return $this->streamWrapperManager->isValidScheme($scheme);
  }

  /**
   * {@inheritdoc}
   */
  public function holdsBytes(string $uri, string $sha256): bool {
    if ($uri === '' || $sha256 === '' || !$this->schemeAvailable($uri)) {
      return FALSE;
    }
    return $this->bytesAlreadyMatch($uri, $sha256);
  }

  /**
   * Returns TRUE when the target uri already holds bytes with the same hash.
   */
  private function bytesAlreadyMatch(string $targetUri, string $expectedHash): bool {
    $real = $this->fileSystem->realpath($targetUri);
    if ($real === FALSE || !is_file($real)) {
      return FALSE;
    }
    $existing = $this->checksum->hashFile($real);
    return $existing !== NULL && hash_equals($expectedHash, $existing);
  }

}
