<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Computes the package checksums.json that anchors integrity verification.
 *
 * The importer recomputes each file's hash on arrival and compares it
 * against the value in checksums.json before reading the file. Any
 * mismatch aborts the import, so a tampered or corrupted package cannot
 * exfiltrate junk into the target.
 */
interface PackageChecksumInterface {

  public const ALGORITHM = 'sha256';

  /**
   * Returns the SHA-256 hex digest of a string.
   */
  public function hashString(string $contents): string;

  /**
   * Returns the SHA-256 hex digest of a file by streaming it.
   *
   * @return string|null
   *   The hex digest, or NULL when the file cannot be read.
   */
  public function hashFile(string $path): ?string;

  /**
   * Wraps a path-to-hash map into the checksums.json shape.
   *
   * @param array<string, string> $pathHashes
   *   Map of package-relative path to SHA-256 hex digest.
   *
   * @return array{algorithm: string, files: array<string, string>}
   *   The checksums.json structure.
   */
  public function manifest(array $pathHashes): array;

}
