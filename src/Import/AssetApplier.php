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

  /**
   * Schemes the applier will accept as asset write destinations.
   *
   * Mirrors `PackageValidator::SAFE_ASSET_SCHEMES`. Duplicated here
   * intentionally: this is the defense-in-depth gate that fires
   * even when the validator is bypassed (planner override, test
   * harness, future caller). If the lists drift, the applier wins
   * — fail closed.
   */
  private const SAFE_ASSET_SCHEMES = ['public://', 'private://'];

  /**
   * Canonical 64-character lowercase-hex SHA-256 pattern. Defense in
   * depth alongside the validator's check on the manifest sha.
   */
  private const SHA256_PATTERN = '/^[a-f0-9]{64}$/';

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

    $sha256 = (string) ($row['sha256'] ?? '');
    if (preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
      return AssetApplyResult::failure(sprintf(
        'Asset row for %s has malformed sha256; refusing to extract.',
        $fileUuid,
      ));
    }
    $packagePath = 'assets/sha256/' . $sha256;
    $targetUri = (string) ($row['uri'] ?? '');

    // Defense in depth — the validator rejects manifests that point
    // at unsafe URIs (absolute paths, `..`, `temporary://`,
    // unknown schemes), but the applier MUST also refuse them in
    // case any caller bypasses validation. Fail closed.
    if (!$this->isSafeAssetUri($targetUri)) {
      return AssetApplyResult::failure(sprintf(
        'Refusing to write asset to %s — only public:// / private:// without traversal are permitted destinations.',
        $targetUri,
      ));
    }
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
   *
   * Returns NULL when the URI's stream wrapper can't resolve its
   * directory — previously this fell back to treating the URI as a
   * literal absolute path, which made the applier accept arbitrary
   * filesystem destinations. The defense-in-depth gate in `apply()`
   * already refuses non-stream-wrapper URIs, but this is the
   * second line: fail closed rather than silently writing outside
   * the stream wrapper.
   */
  private function resolveTargetRealPath(string $targetUri): ?string {
    $directory = $this->fileSystem->dirname($targetUri);
    $directoryReal = $this->fileSystem->realpath($directory);
    if ($directoryReal === FALSE) {
      return NULL;
    }
    return rtrim($directoryReal, '/') . '/' . basename($targetUri);
  }

  /**
   * Mirrors `PackageValidator::isSafeAssetUri()` for the applier's
   * defense-in-depth check. Rejects anything outside
   * `public://` / `private://`, plus traversal sequences and
   * empty-tail URIs (the path inside the wrapper must be non-empty).
   */
  private function isSafeAssetUri(string $uri): bool {
    if ($uri === '' || strpos($uri, "\0") !== FALSE) {
      return FALSE;
    }
    foreach (self::SAFE_ASSET_SCHEMES as $safe) {
      if (str_starts_with($uri, $safe)) {
        $tail = substr($uri, strlen($safe));
        if (str_contains($tail, '..')) {
          return FALSE;
        }
        return $tail !== '' && $tail !== '/';
      }
    }
    return FALSE;
  }

  /**
   * @return array<string, mixed>|null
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
   *
   * Non-stream-wrapped paths are NOT accepted here — `isSafeAssetUri`
   * above already rejects them, but if any caller reaches this
   * method with one, we treat it as unavailable rather than falling
   * through to the filesystem.
   */
  private function schemeAvailable(string $uri): bool {
    $scheme = $this->streamWrapperManager->getScheme($uri);
    if ($scheme === FALSE || $scheme === '') {
      return FALSE;
    }
    return $this->streamWrapperManager->isValidScheme($scheme);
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
