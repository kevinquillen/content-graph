<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Stateful ZIP-based promotion package writer.
 *
 * Streams each entry into a temporary file as it arrives and atomically
 * renames the temp onto the destination only at close(). A crash or
 * explicit abort() leaves the destination untouched. checksums.json is
 * composed inside close() so it covers every other entry.
 */
final class ZipPackageWriter implements PackageWriterInterface {

  private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

  /**
   * Active zip handle, or NULL when not in an open() session.
   */
  private ?\ZipArchive $zip = NULL;

  /**
   * Destination path for the final renamed archive.
   */
  private ?string $outputPath = NULL;

  /**
   * Temporary path the zip is currently writing to.
   */
  private ?string $tempPath = NULL;

  /**
   * Running map of package-relative path => sha256 hex digest.
   *
   * @var array<string, string>
   */
  private array $hashes = [];

  /**
   * Tracks whether writeGraph()/writeManifest() have been called.
   *
   * @var array<string, bool>
   */
  private array $written = ['graph' => FALSE, 'manifest' => FALSE];

  public function __construct(
    private readonly PackageChecksumInterface $checksum,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function open(string $outputPath): void {
    if ($this->zip !== NULL) {
      throw new \LogicException('Writer is already open; close() or abort() before opening another package.');
    }
    $this->outputPath = $outputPath;
    $this->tempPath = $outputPath . '.partial-' . bin2hex(random_bytes(6));
    $this->hashes = [];
    $this->written = ['graph' => FALSE, 'manifest' => FALSE];

    $zip = new \ZipArchive();
    $status = $zip->open($this->tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    if ($status !== TRUE) {
      $this->outputPath = NULL;
      $this->tempPath = NULL;
      throw new \RuntimeException(sprintf('Unable to open zip at %s (ZipArchive code %d).', $outputPath, $status));
    }
    $this->zip = $zip;
  }

  /**
   * {@inheritdoc}
   */
  public function writeGraph(array $graph): void {
    $this->assertOpen();
    if ($this->written['graph']) {
      throw new \LogicException('graph.json has already been written for this package.');
    }
    $this->writeJson('graph.json', $graph);
    $this->written['graph'] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function writeEntity(string $packagePath, array $payload): void {
    $this->assertOpen();
    if ($packagePath === '') {
      throw new \InvalidArgumentException('Entity package path must not be empty.');
    }
    $this->writeJson($packagePath, $payload);
  }

  /**
   * {@inheritdoc}
   */
  public function writeAsset(Asset $asset): void {
    $this->assertOpen();
    $path = $asset->packagePath();
    if (isset($this->hashes[$path])) {
      // Same content-addressed bytes already written; skip without error.
      return;
    }
    if (!$this->zip->addFile($asset->realPath, $path)) {
      throw new \RuntimeException(sprintf('Failed to add asset %s to package.', $asset->realPath));
    }
    // AssetCollector already streamed the bytes through SHA-256 once; reuse
    // its result instead of hashing them a second time.
    $this->hashes[$path] = $asset->sha256;
  }

  /**
   * {@inheritdoc}
   */
  public function writeManifest(array $manifest): void {
    $this->assertOpen();
    if ($this->written['manifest']) {
      throw new \LogicException('manifest.json has already been written for this package.');
    }
    $this->writeJson('manifest.json', $manifest);
    $this->written['manifest'] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function close(): void {
    $this->assertOpen();
    if (!$this->written['graph']) {
      throw new \LogicException('Cannot close package without graph.json.');
    }
    if (!$this->written['manifest']) {
      throw new \LogicException('Cannot close package without manifest.json.');
    }

    try {
      $checksumJson = json_encode(
        $this->checksum->manifest($this->hashes),
        self::JSON_FLAGS,
      );
      $this->zip->addFromString('checksums.json', $checksumJson);

      if (!$this->zip->close()) {
        throw new \RuntimeException(sprintf('Failed to finalize zip at %s.', $this->tempPath));
      }
      $this->zip = NULL;

      if (!rename($this->tempPath, $this->outputPath)) {
        throw new \RuntimeException(sprintf('Failed to move package into place at %s.', $this->outputPath));
      }
    } catch (\Throwable $e) {
      $this->abort();
      throw $e;
    } finally {
      $this->reset();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function abort(): void {
    if ($this->zip !== NULL) {
      // Best-effort close; ignore errors because we are already aborting.
      @$this->zip->close();
      $this->zip = NULL;
    }
    if ($this->tempPath !== NULL && file_exists($this->tempPath)) {
      @unlink($this->tempPath);
    }
    $this->reset();
  }

  /**
   * Adds a JSON-encoded payload and records its hash for checksums.json.
   */
  private function writeJson(string $path, array $payload): void {
    $json = json_encode($payload, self::JSON_FLAGS);
    $this->zip->addFromString($path, $json);
    $this->hashes[$path] = $this->checksum->hashString($json);
  }

  /**
   * Asserts open() has been called and the zip is ready to receive writes.
   */
  private function assertOpen(): void {
    if ($this->zip === NULL) {
      throw new \LogicException('Writer is not open; call open($path) first.');
    }
  }

  /**
   * Resets state so the writer can serve another open()/close() cycle.
   */
  private function reset(): void {
    $this->zip = NULL;
    $this->outputPath = NULL;
    $this->tempPath = NULL;
    $this->hashes = [];
    $this->written = ['graph' => FALSE, 'manifest' => FALSE];
  }

}
