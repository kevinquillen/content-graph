<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * ZIP-based promotion package reader.
 *
 * Parses manifest.json, graph.json, and checksums.json eagerly on open()
 * because the planner/validator always read them and they are small. Entity
 * payloads are streamed via iterateEntities() so a 50k-entity package
 * never holds every payload in memory at once. Asset bytes are streamed
 * on demand via extractAssetTo() or openAssetStream().
 *
 * Path-traversal defense lives in PackageValidator, not here. The reader
 * exposes raw entry names; validation refuses unsafe ones. Keep this
 * layer thin.
 */
final class ZipPackageReader implements PackageReaderInterface {

  private const CONTROL_FILES = ['manifest.json', 'graph.json', 'checksums.json', 'assets.json'];

  /**
   * Active archive handle, or NULL when not in an open() session.
   */
  private ?\ZipArchive $zip = NULL;

  /**
   * Parsed manifest.json contents, or NULL until loaded.
   *
   * @var array|null
   */
  private ?array $manifest = NULL;

  /**
   * Parsed graph.json contents, or NULL until loaded.
   *
   * @var array|null
   */
  private ?array $graph = NULL;

  /**
   * Parsed checksums.json contents, or NULL until loaded.
   *
   * @var array|null
   */
  private ?array $checksums = NULL;

  /**
   * Parsed assets.json contents, or NULL when absent or not yet loaded.
   *
   * @var array|null
   */
  private ?array $assetsManifest = NULL;

  /**
   * Whether an assets.json load has been attempted this session.
   *
   * @var bool
   */
  private bool $assetsManifestLoaded = FALSE;

  /**
   * Pre-computed list of entity payload entry names.
   *
   * @var list<string>|null
   */
  private ?array $entityPaths = NULL;

  /**
   * Pre-computed list of asset entry names.
   *
   * @var list<string>|null
   */
  private ?array $assetPaths = NULL;

  /**
   * {@inheritdoc}
   */
  public function open(string $path): void {
    if ($this->zip !== NULL) {
      throw new \LogicException('Reader is already open; close() before opening another package.');
    }
    if (!is_file($path)) {
      throw new \RuntimeException(sprintf('Package archive not found at %s.', $path));
    }

    $zip = new \ZipArchive();
    $status = $zip->open($path, \ZipArchive::RDONLY);
    if ($status !== TRUE) {
      throw new \RuntimeException(sprintf('Unable to open package archive at %s (ZipArchive code %d).', $path, $status));
    }
    $this->zip = $zip;

    try {
      $this->manifest = $this->readJson('manifest.json');
      $this->graph = $this->readJson('graph.json');
      $this->checksums = $this->readJson('checksums.json');
      // assets.json is optional — packages with no file assets omit it.
      $this->assetsManifest = $this->readOptionalJson('assets.json');
      $this->assetsManifestLoaded = TRUE;
      $this->indexEntries();
    }
    catch (\Throwable $e) {
      $this->close();
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function close(): void {
    if ($this->zip !== NULL) {
      @$this->zip->close();
      $this->zip = NULL;
    }
    $this->manifest = NULL;
    $this->graph = NULL;
    $this->checksums = NULL;
    $this->assetsManifest = NULL;
    $this->assetsManifestLoaded = FALSE;
    $this->entityPaths = NULL;
    $this->assetPaths = NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getManifest(): array {
    $this->assertOpen();
    return $this->manifest ?? throw new \RuntimeException('manifest.json missing from package.');
  }

  /**
   * {@inheritdoc}
   */
  public function getGraph(): array {
    $this->assertOpen();
    return $this->graph ?? throw new \RuntimeException('graph.json missing from package.');
  }

  /**
   * {@inheritdoc}
   */
  public function getChecksums(): array {
    $this->assertOpen();
    return $this->checksums ?? throw new \RuntimeException('checksums.json missing from package.');
  }

  /**
   * {@inheritdoc}
   */
  public function getAssetsManifest(): ?array {
    $this->assertOpen();
    return $this->assetsManifest;
  }

  /**
   * {@inheritdoc}
   */
  public function iterateEntities(): \Generator {
    $this->assertOpen();
    foreach ($this->entityPaths ?? [] as $path) {
      $contents = $this->zip->getFromName($path);
      if ($contents === FALSE) {
        // Should not happen because indexEntries() saw it, but keep the
        // loop resilient to mid-iteration archive issues.
        continue;
      }
      $payload = json_decode($contents, TRUE, 512, JSON_THROW_ON_ERROR);
      yield ['path' => $path, 'payload' => $payload];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function listAssetPaths(): array {
    $this->assertOpen();
    return $this->assetPaths ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function listEntries(): array {
    $this->assertOpen();
    $entries = [];
    for ($i = 0; $i < $this->zip->numFiles; $i++) {
      $name = $this->zip->getNameIndex($i);
      if ($name !== FALSE) {
        $entries[] = $name;
      }
    }
    return $entries;
  }

  /**
   * {@inheritdoc}
   */
  public function listEntryStats(): array {
    $this->assertOpen();
    $stats = [];
    for ($i = 0; $i < $this->zip->numFiles; $i++) {
      $stat = $this->zip->statIndex($i);
      if ($stat === FALSE || !isset($stat['name'])) {
        continue;
      }
      $stats[(string) $stat['name']] = [
        // Reported by the zip's central directory — no decompression
        // performed. A malicious archive could lie about either value,
        // but the validator's later streaming-hash pass would catch
        // a lie about uncompressed size by failing the per-entry cap
        // when the actual read exceeds the declared bytes.
        'compressed' => (int) ($stat['comp_size'] ?? 0),
        'uncompressed' => (int) ($stat['size'] ?? 0),
      ];
    }
    return $stats;
  }

  /**
   * {@inheritdoc}
   */
  public function extractAssetTo(string $packagePath, string $destinationPath): bool {
    $this->assertOpen();
    $stream = $this->openAssetStream($packagePath);
    if ($stream === FALSE) {
      return FALSE;
    }
    $out = @fopen($destinationPath, 'wb');
    if ($out === FALSE) {
      fclose($stream);
      throw new \RuntimeException(sprintf('Cannot open destination %s for writing.', $destinationPath));
    }
    try {
      stream_copy_to_stream($stream, $out);
    } finally {
      fclose($stream);
      fclose($out);
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function openAssetStream(string $packagePath) {
    $this->assertOpen();
    if ($this->zip->locateName($packagePath) === FALSE) {
      return FALSE;
    }
    return $this->zip->getStream($packagePath);
  }

  /**
   * Reads and JSON-decodes a control file. Throws when the file is missing.
   */
  private function readJson(string $name): array {
    $contents = $this->zip->getFromName($name);
    if ($contents === FALSE) {
      throw new \RuntimeException(sprintf('Required package file %s is missing.', $name));
    }
    return json_decode($contents, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Reads and JSON-decodes an optional control file. Returns NULL when absent.
   */
  private function readOptionalJson(string $name): ?array {
    $contents = $this->zip->getFromName($name);
    if ($contents === FALSE) {
      return NULL;
    }
    return json_decode($contents, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Categorizes archive entries into entity payloads and asset paths.
   */
  private function indexEntries(): void {
    $entities = [];
    $assets = [];
    for ($i = 0; $i < $this->zip->numFiles; $i++) {
      $name = $this->zip->getNameIndex($i);
      if ($name === FALSE) {
        continue;
      }
      if (in_array($name, self::CONTROL_FILES, TRUE)) {
        continue;
      }
      if (str_starts_with($name, 'entities/') && str_ends_with($name, '.json')) {
        $entities[] = $name;
        continue;
      }
      if (str_starts_with($name, 'assets/sha256/')) {
        $assets[] = $name;
        continue;
      }
      // Unknown top-level entries are not categorized here; the validator
      // decides whether they are tolerated.
    }
    sort($entities);
    sort($assets);
    $this->entityPaths = $entities;
    $this->assetPaths = $assets;
  }

  /**
   * Asserts the reader is in an open session.
   */
  private function assertOpen(): void {
    if ($this->zip === NULL) {
      throw new \LogicException('Reader is not open; call open($path) first.');
    }
  }

}
