<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;

/**
 * Resolves file entities into content-addressed Asset records.
 *
 * SHA-256 of the file body is computed via streaming so large files do not
 * pin the entire content into memory.
 */
final readonly class AssetCollector implements AssetCollectorInterface {

  /**
   * Stream chunk size for hashing.
   *
   * 1 MiB strikes a balance between syscalls and memory ceiling.
   */
  private const HASH_CHUNK_BYTES = 1048576;

  public function __construct(
    private FileSystemInterface $fileSystem,
    private StreamWrapperManagerInterface $streamWrapperManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function collect(iterable $files, bool $includePrivate = FALSE): array {
    $assets = [];
    $warnings = [];
    $seen = [];

    foreach ($files as $file) {
      if (!$file instanceof FileInterface) {
        continue;
      }
      $uri = (string) $file->getFileUri();
      $scheme = $this->streamWrapperManager->getScheme($uri);
      if ($scheme === 'private' && !$includePrivate) {
        $warnings[] = sprintf(
          'Skipped private:// file %s (uuid: %s); pass --include-private-files to opt in.',
          $file->getFilename(),
          (string) $file->uuid(),
        );
        continue;
      }
      $real_path = $this->fileSystem->realpath($uri);
      if ($real_path === FALSE || !is_readable($real_path)) {
        $warnings[] = sprintf(
          'File %s (uuid: %s) is unreadable at %s and was not included.',
          $file->getFilename(),
          (string) $file->uuid(),
          $uri,
        );
        continue;
      }
      $hash = $this->hashFile($real_path);
      if ($hash === NULL) {
        $warnings[] = sprintf(
          'Failed to hash file %s (uuid: %s); skipped.',
          $file->getFilename(),
          (string) $file->uuid(),
        );
        continue;
      }
      // Dedupe identical bytes: the same hash from multiple file entities
      // resolves to a single asset on disk. The manifest still records each
      // file entity separately; only the bytes are deduplicated.
      if (isset($seen[$hash])) {
        continue;
      }
      $seen[$hash] = TRUE;

      $size = filesize($real_path);
      $assets[] = new Asset(
        fileUuid: (string) $file->uuid(),
        sha256: $hash,
        size: $size === FALSE ? 0 : (int) $size,
        mime: (string) $file->getMimeType(),
        filename: (string) $file->getFilename(),
        uri: $uri,
        realPath: $real_path,
      );
    }

    usort($assets, static fn (Asset $a, Asset $b): int => $a->sha256 <=> $b->sha256);
    return [
      'assets' => $assets,
      'warnings' => $warnings,
    ];
  }

  /**
   * Streams a file through hash_update to avoid loading it whole into memory.
   */
  private function hashFile(string $path): ?string {
    $handle = @fopen($path, 'rb');
    if ($handle === FALSE) {
      return NULL;
    }
    $ctx = hash_init('sha256');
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

}
