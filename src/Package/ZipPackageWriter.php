<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Writes promotion packages as ZIP archives.
 *
 * The writer streams each entry into a temporary file and atomically renames
 * it to the destination on success; a crashed write leaves the destination
 * untouched. checksums.json is composed last so it includes every other
 * file in the archive.
 */
final readonly class ZipPackageWriter implements PackageWriterInterface {

  private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

  public function __construct(
    private PackageChecksumInterface $checksum,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function write(
    string $outputPath,
    array $manifest,
    array $graph,
    array $entities,
    array $assets,
  ): void {
    $tempPath = $outputPath . '.partial-' . bin2hex(random_bytes(6));

    $zip = new \ZipArchive();
    $status = $zip->open($tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    if ($status !== TRUE) {
      throw new \RuntimeException(sprintf('Unable to open zip at %s (ZipArchive code %d).', $tempPath, $status));
    }

    try {
      $hashes = [];

      $manifestJson = $this->encode($manifest);
      $zip->addFromString('manifest.json', $manifestJson);
      $hashes['manifest.json'] = $this->checksum->hashString($manifestJson);

      $graphJson = $this->encode($graph);
      $zip->addFromString('graph.json', $graphJson);
      $hashes['graph.json'] = $this->checksum->hashString($graphJson);

      foreach ($entities as $packagePath => $payload) {
        if (!is_string($packagePath) || $packagePath === '') {
          throw new \InvalidArgumentException('Entity payload paths must be non-empty strings.');
        }
        $json = $this->encode($payload);
        $zip->addFromString($packagePath, $json);
        $hashes[$packagePath] = $this->checksum->hashString($json);
      }

      foreach ($assets as $asset) {
        if (!$asset instanceof Asset) {
          throw new \InvalidArgumentException('Asset list must contain Asset instances.');
        }
        $path = $asset->packagePath();
        if (!$zip->addFile($asset->realPath, $path)) {
          throw new \RuntimeException(sprintf('Failed to add asset %s to package.', $asset->realPath));
        }
        // The asset's sha256 was computed by the collector; reuse it rather
        // than re-streaming the file just to satisfy checksums.json.
        $hashes[$path] = $asset->sha256;
      }

      $checksumJson = $this->encode($this->checksum->manifest($hashes));
      $zip->addFromString('checksums.json', $checksumJson);

      if (!$zip->close()) {
        throw new \RuntimeException(sprintf('Failed to finalize zip at %s.', $tempPath));
      }

      if (!rename($tempPath, $outputPath)) {
        throw new \RuntimeException(sprintf('Failed to move package into place at %s.', $outputPath));
      }
    } catch (\Throwable $e) {
      // Clean up the partial file so a failed write leaves no junk behind.
      if (file_exists($tempPath)) {
        @unlink($tempPath);
      }
      throw $e;
    }
  }

  private function encode(array $payload): string {
    return json_encode($payload, self::JSON_FLAGS);
  }

}
