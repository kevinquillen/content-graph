<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Immutable record describing one binary asset bound for a package.
 *
 * Assets are content-addressed inside the zip at `assets/sha256/{sha256}`,
 * so the file's URI on the source site does not transfer. The original URI
 * is retained on the record purely so the manifest can surface it in audit
 * logs and so the importer can choose a destination scheme deterministically.
 */
final readonly class Asset {

  public function __construct(
    public string $fileUuid,
    public string $sha256,
    public int $size,
    public string $mime,
    public string $filename,
    public string $uri,
    public string $realPath,
  ) {
  }

  /**
   * Relative path inside the package zip.
   */
  public function packagePath(): string {
    return 'assets/sha256/' . $this->sha256;
  }

}
