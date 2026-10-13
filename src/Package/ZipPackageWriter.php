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
 *
 * ## ZIP64 and archive size
 *
 * Modern libzip (1.6+, shipped with PHP 8.x) writes ZIP64 extensions
 * automatically when any of the standard ZIP boundaries would otherwise
 * be exceeded:
 *   - more than 65,535 entries in an archive
 *   - any single entry larger than 4 GiB
 *   - total archive size larger than 4 GiB
 * No explicit flag is required from PHP's ZipArchive API.
 *
 * Even with ZIP64, large single-archive packages are operationally awkward
 * (slow open in tools, long importer runs, painful restart-on-failure).
 * For exports likely to exceed entry/size budgets, use the chunked output
 * mode on the package builder which writes many small zips instead of one
 * huge one. MAX_ENTRIES_PER_ARCHIVE is a defensive cap that throws long
 * before libzip's limits and points the operator at chunked output.
 */
final class ZipPackageWriter implements PackageWriterInterface {

  private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

  /**
   * Soft cap on entries per archive.
   *
   * Set well below the 65,535 pre-ZIP64 limit so even consumers that don't
   * understand ZIP64 can still open the archive, and well below operational
   * pain points (zip viewer slowness, importer batch size). Operators
   * exceeding this should switch to chunked output mode.
   */
  public const MAX_ENTRIES_PER_ARCHIVE = 50000;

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
   * Tracks which control files have been written.
   *
   * Covers writeGraph(), writeManifest(), and writeAssetsManifest().
   *
   * @var array<string, bool>
   */
  private array $written = ['graph' => FALSE, 'manifest' => FALSE, 'assets' => FALSE];

  /**
   * Live count of entries added to the archive (entities + assets + control).
   */
  private int $entryCount = 0;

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
    $this->written = ['graph' => FALSE, 'manifest' => FALSE, 'assets' => FALSE];
    $this->entryCount = 0;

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
  public function writeAssetsManifest(array $assetsManifest): void {
    $this->assertOpen();
    if ($this->written['assets']) {
      throw new \LogicException('assets.json has already been written for this package.');
    }
    $this->writeJson('assets.json', $assetsManifest);
    $this->written['assets'] = TRUE;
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
    $this->assertWithinEntryBudget();
    if (!$this->zip->addFile($asset->realPath, $path)) {
      throw new \RuntimeException(sprintf('Failed to add asset %s to package.', $asset->realPath));
    }
    // AssetCollector already streamed the bytes through SHA-256 once; reuse
    // its result instead of hashing them a second time.
    $this->hashes[$path] = $asset->sha256;
    $this->entryCount++;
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

      // A failed close() still releases the archive, so the handle is
      // dropped either way; closing it again would throw a ValueError.
      $zip = $this->zip;
      $this->zip = NULL;
      if (!@$zip->close()) {
        throw new \RuntimeException(sprintf('Failed to finalize zip at %s: %s', $this->tempPath, $zip->getStatusString()));
      }

      if (!rename($this->tempPath, $this->outputPath)) {
        throw new \RuntimeException(sprintf('Failed to move package into place at %s.', $this->outputPath));
      }
    }
    catch (\Throwable $e) {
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
      // The @ silences warnings only, and a released archive throws.
      try {
        @$this->zip->close();
      }
      catch (\ValueError) {
      }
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
    $this->assertWithinEntryBudget();
    $json = json_encode($payload, self::JSON_FLAGS);
    $this->zip->addFromString($path, $json);
    $this->hashes[$path] = $this->checksum->hashString($json);
    $this->entryCount++;
  }

  /**
   * Throws when an archive is about to exceed its entry budget.
   *
   * Catches scale problems at the writer boundary with a clear,
   * actionable message instead of a cryptic libzip failure 49,000
   * entities into a hot bulk export.
   */
  private function assertWithinEntryBudget(): void {
    if ($this->entryCount >= self::MAX_ENTRIES_PER_ARCHIVE) {
      throw new \RuntimeException(sprintf(
        'Package archive would exceed %d entries. Switch to chunked output mode (export-package --chunk-size=...) so the export produces multiple smaller zips.',
        self::MAX_ENTRIES_PER_ARCHIVE,
      ));
    }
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
    $this->written = ['graph' => FALSE, 'manifest' => FALSE, 'assets' => FALSE];
    $this->entryCount = 0;
  }

}
