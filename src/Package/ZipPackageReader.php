<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * ZIP-based promotion package reader.
 *
 * Parses manifest.json, graph.json, and checksums.json eagerly on open()
 * because the planner/validator always read them. Entity payloads are
 * streamed via iterateEntities() so a 50k-entity package never holds every
 * payload in memory at once. Asset bytes are streamed on demand via
 * extractAssetTo() or openAssetStream().
 *
 * Every entry this class decodes in memory is size-capped before it is
 * inflated, because the decoding happens before PackageValidator gets to
 * run its zip-bomb checks: open() reads the control files, and the
 * validator itself iterates the entities. A small control file declaring
 * gigabytes would otherwise exhaust PHP memory first. Two checks, because
 * the central directory is the archive's own claim: the declared size is
 * refused up front, cheaply, and the read itself is a counted stream that
 * stops one byte past the cap, so an archive understating an entry is
 * refused on the bytes it actually inflates. Assets are streamed, never
 * decoded, so they are bounded by the validator's per-entry limit
 * instead.
 *
 * Path-traversal defense lives in PackageValidator, not here. The reader
 * exposes raw entry names; validation refuses unsafe ones. Keep this
 * layer thin.
 */
final class ZipPackageReader implements PackageReaderInterface {

  private const CONTROL_FILES = ['manifest.json', 'graph.json', 'checksums.json', 'assets.json'];

  /**
   * Default cap on a control file's uncompressed size (128 MiB).
   *
   * The graph.json file is the large one: it lists every entity and edge,
   * which on a package at the 50,000-entry cap reaches tens of megabytes.
   * Decoding JSON takes several times its size in memory, so far beyond
   * this the process would run out of memory anyway; failing on the cap
   * says why.
   */
  public const DEFAULT_MAX_CONTROL_FILE_BYTES = 128 * 1024 * 1024;

  /**
   * Default cap on one entity payload's uncompressed size (32 MiB).
   *
   * One entity's fields, including a large Layout Builder or Canvas tree,
   * are far below this. Before it existed the only bound was the
   * validator's 2 GiB per-entry limit, which exists for assets.
   */
  public const DEFAULT_MAX_ENTITY_FILE_BYTES = 32 * 1024 * 1024;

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

  public function __construct(
    private readonly int $maxControlFileBytes = self::DEFAULT_MAX_CONTROL_FILE_BYTES,
    private readonly int $maxEntityFileBytes = self::DEFAULT_MAX_ENTITY_FILE_BYTES,
  ) {
  }

  /**
   * Service factory that reads the caps from content_graph.async config.
   *
   * A missing or non-positive value falls back to the default, so a site
   * whose config predates these keys gets the defaults.
   */
  public static function fromConfig(ConfigFactoryInterface $configFactory): self {
    $config = $configFactory->get('content_graph.async');
    $control = (int) $config->get('package_max_control_file_bytes');
    $entity = (int) $config->get('package_max_entity_file_bytes');

    return new self(
      maxControlFileBytes: $control > 0 ? $control : self::DEFAULT_MAX_CONTROL_FILE_BYTES,
      maxEntityFileBytes: $entity > 0 ? $entity : self::DEFAULT_MAX_ENTITY_FILE_BYTES,
    );
  }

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
      $contents = $this->readBounded($path, $this->maxEntityFileBytes);
      if ($contents === NULL) {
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
    $contents = $this->readBounded($name, $this->maxControlFileBytes);
    if ($contents === NULL) {
      throw new \RuntimeException(sprintf('Required package file %s is missing.', $name));
    }
    return json_decode($contents, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Reads and JSON-decodes an optional control file. Returns NULL when absent.
   */
  private function readOptionalJson(string $name): ?array {
    $contents = $this->readBounded($name, $this->maxControlFileBytes);
    if ($contents === NULL) {
      return NULL;
    }
    return json_decode($contents, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Reads one entry into memory, refusing it if it would exceed a cap.
   *
   * @param string $name
   *   The entry name.
   * @param int $limit
   *   The most uncompressed bytes the entry may hold.
   *
   * @return string|null
   *   The entry's contents, or NULL when the archive has no such entry.
   *
   * @throws \Drupal\content_graph\Package\PackageEntryTooLargeException
   *   When the entry declares, or inflates to, more than $limit.
   */
  private function readBounded(string $name, int $limit): ?string {
    $stat = $this->zip->statName($name);
    if ($stat === FALSE) {
      return NULL;
    }

    $declared = (int) ($stat['size'] ?? 0);
    if ($declared > $limit) {
      throw new PackageEntryTooLargeException(sprintf(
        'Package entry %s declares %d bytes uncompressed, above the %d byte limit for it; refused before decompressing.',
        $name,
        $declared,
        $limit,
      ));
    }

    $stream = $this->zip->getStream($name);
    if ($stream === FALSE) {
      return NULL;
    }

    try {
      $contents = stream_get_contents($stream, $limit + 1);
    }
    finally {
      fclose($stream);
    }

    if ($contents === FALSE) {
      return NULL;
    }

    if (strlen($contents) > $limit) {
      throw new PackageEntryTooLargeException(sprintf(
        'Package entry %s inflates past the %d byte limit for it, despite declaring %d bytes; refused.',
        $name,
        $limit,
        $declared,
      ));
    }

    return $contents;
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
