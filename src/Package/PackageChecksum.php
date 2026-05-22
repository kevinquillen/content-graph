<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Default SHA-256 implementation for package integrity verification.
 */
final readonly class PackageChecksum implements PackageChecksumInterface {

  private const HASH_CHUNK_BYTES = 1048576;

  /**
   * {@inheritdoc}
   */
  public function hashString(string $contents): string {
    return hash(self::ALGORITHM, $contents);
  }

  /**
   * {@inheritdoc}
   */
  public function hashFile(string $path): ?string {
    $handle = @fopen($path, 'rb');
    if ($handle === FALSE) {
      return NULL;
    }
    $ctx = hash_init(self::ALGORITHM);
    while (!feof($handle)) {
      $chunk = fread($handle, self::HASH_CHUNK_BYTES);
      if ($chunk === FALSE) {
        fclose($handle);
        return NULL;
      }
      if ($chunk !== '') {
        hash_update($ctx, $chunk);
      }
    }
    fclose($handle);
    return hash_final($ctx);
  }

  /**
   * {@inheritdoc}
   */
  public function manifest(array $pathHashes): array {
    ksort($pathHashes);
    return [
      'algorithm' => self::ALGORITHM,
      'files' => $pathHashes,
    ];
  }

}
