<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\Package\PackageChecksumInterface;
use Drupal\content_graph\Package\PackageManifestBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;

/**
 * Default package validator.
 *
 * Enforces five lines of defense in order:
 *
 *   1. Required control files exist (manifest, graph, checksums).
 *   2. Manifest schema version is in the supported range.
 *   3. Every entry name is in a known prefix and contains no traversal
 *      sequences — the archive cannot extract outside its sandbox.
 *   4. Total and per-entry sizes stay under configured ceilings.
 *   5. Every entry's content matches its checksums.json digest, so any
 *      bit-flip or tamper attempt fails closed.
 *
 * Entity payload shape is also smoke-checked (entity_type / uuid / bundle
 * present); deeper semantic validation belongs to the planner because it
 * needs the target site's schema to be meaningful.
 */
final readonly class PackageValidator implements PackageValidatorInterface {

  /**
   * Highest manifest schema version this validator understands.
   */
  private const SUPPORTED_SCHEMA_VERSION = PackageManifestBuilderInterface::SCHEMA;

  /**
   * Maximum total uncompressed package size in bytes (default 5 GiB).
   */
  public const DEFAULT_MAX_TOTAL_BYTES = 5 * 1024 * 1024 * 1024;

  /**
   * Maximum single-entry uncompressed size in bytes (default 2 GiB).
   *
   * Pre-ZIP64 single-entry max is 4 GiB. Stay well below to keep
   * single-archive packages opening cleanly in legacy tools.
   */
  public const DEFAULT_MAX_ENTRY_BYTES = 2 * 1024 * 1024 * 1024;

  /**
   * Allowed top-level prefixes for archive entries.
   */
  private const ALLOWED_PREFIXES = [
    'manifest.json',
    'graph.json',
    'checksums.json',
    'assets.json',
    'entities/',
    'assets/sha256/',
  ];

  /**
   * Streaming hash chunk size; matches AssetCollector to avoid surprises.
   */
  private const HASH_CHUNK_BYTES = 1048576;

  public function __construct(
    private PackageChecksumInterface $checksum,
    private int $maxTotalBytes = self::DEFAULT_MAX_TOTAL_BYTES,
    private int $maxEntryBytes = self::DEFAULT_MAX_ENTRY_BYTES,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function validate(PackageReaderInterface $reader): array {
    $errors = [];
    $warnings = [];

    // Step 1: control files must be present. The reader's open() already
    // enforces manifest/graph/checksums; if we got here they exist. Just
    // sanity-check the structural shape.
    $manifest = $reader->getManifest();
    if (!is_array($manifest['counts'] ?? NULL) || !isset($manifest['package_uuid'])) {
      $errors[] = 'manifest.json is missing required fields (package_uuid, counts).';
      return $this->result($errors, $warnings);
    }

    // Step 2: schema version. We accept the current version and silently
    // tolerate older versions (a future migration helper could upcast).
    $schema = (string) ($manifest['schema'] ?? '');
    if ($schema !== self::SUPPORTED_SCHEMA_VERSION) {
      $errors[] = sprintf(
        'Unsupported manifest schema %s (supported: %s).',
        $schema === '' ? '(empty)' : $schema,
        self::SUPPORTED_SCHEMA_VERSION,
      );
    }

    // Step 3: every entry must sit under an allowed prefix and contain no
    // traversal sequences. This is the path-safety boundary.
    $entries = $reader->listEntries();
    foreach ($entries as $entry) {
      if (!$this->entryNameIsSafe($entry)) {
        $errors[] = sprintf('Refusing to process unsafe entry name: %s', $entry);
        continue;
      }
      if (!$this->entryNameIsAllowed($entry)) {
        $errors[] = sprintf('Entry %s is outside allowed package prefixes.', $entry);
      }
    }

    // Step 4 + 5: sizes and checksums. Walk entries once, computing each
    // entry's size and hash via streaming so the validator never pulls a
    // huge asset entirely into PHP memory.
    $checksums = $reader->getChecksums();
    if (($checksums['algorithm'] ?? '') !== PackageChecksumInterface::ALGORITHM) {
      $errors[] = sprintf(
        'Unsupported checksum algorithm %s (expected %s).',
        (string) ($checksums['algorithm'] ?? '(missing)'),
        PackageChecksumInterface::ALGORITHM,
      );
    }
    $expected = is_array($checksums['files'] ?? NULL) ? $checksums['files'] : [];

    $totalBytes = 0;
    foreach ($entries as $entry) {
      if ($entry === 'checksums.json') {
        // The checksums file does not hash itself.
        continue;
      }
      [$bytes, $hash] = $this->streamHashEntry($reader, $entry);
      if ($hash === NULL) {
        $errors[] = sprintf('Could not read entry %s for verification.', $entry);
        continue;
      }
      $totalBytes += $bytes;
      if ($bytes > $this->maxEntryBytes) {
        $errors[] = sprintf('Entry %s exceeds per-entry size limit (%d bytes > %d).', $entry, $bytes, $this->maxEntryBytes);
      }
      if (!isset($expected[$entry])) {
        $errors[] = sprintf('No checksum recorded for entry %s.', $entry);
        continue;
      }
      if (!hash_equals((string) $expected[$entry], $hash)) {
        $errors[] = sprintf('Checksum mismatch for entry %s.', $entry);
      }
    }
    if ($totalBytes > $this->maxTotalBytes) {
      $errors[] = sprintf('Package exceeds total size limit (%d bytes > %d).', $totalBytes, $this->maxTotalBytes);
    }

    // Step 6: smoke-check entity payload shape. Cheap and catches a class
    // of "looks like JSON but is not an entity" tamper attempts before the
    // planner tries to act on it. Wrap iteration so JSON-decode failures
    // on tampered payloads surface as validation errors rather than aborting
    // the validator before all problems are reported.
    try {
      foreach ($reader->iterateEntities() as $entry) {
        $payload = $entry['payload'];
        foreach (['entity_type', 'uuid', 'bundle'] as $field) {
          if (!isset($payload[$field]) || $payload[$field] === '') {
            $errors[] = sprintf('Entity payload %s missing required field %s.', $entry['path'], $field);
          }
        }
      }
    }
    catch (\JsonException $e) {
      $errors[] = sprintf('Entity payload JSON could not be decoded: %s', $e->getMessage());
    }

    return $this->result($errors, $warnings);
  }

  /**
   * Streams one archive entry through SHA-256.
   *
   * @return array{0: int, 1: string|null}
   *   [bytes-read, sha256-hex] or [bytes-read, NULL] when the stream
   *   could not be opened.
   */
  private function streamHashEntry(PackageReaderInterface $reader, string $entry): array {
    $stream = $reader->openAssetStream($entry);
    if ($stream === FALSE) {
      return [0, NULL];
    }
    $ctx = hash_init(PackageChecksumInterface::ALGORITHM);
    $bytes = 0;
    while (!feof($stream)) {
      $chunk = fread($stream, self::HASH_CHUNK_BYTES);
      if ($chunk === FALSE) {
        fclose($stream);
        return [$bytes, NULL];
      }
      if ($chunk === '') {
        continue;
      }
      $bytes += strlen($chunk);
      hash_update($ctx, $chunk);
    }
    fclose($stream);
    return [$bytes, hash_final($ctx)];
  }

  /**
   * Defense-in-depth path-safety check.
   *
   * Rejects traversal sequences, absolute paths, drive letters, null
   * bytes, and entries that resolve to "outside" the archive root.
   */
  private function entryNameIsSafe(string $entry): bool {
    if ($entry === '') {
      return FALSE;
    }
    if (strpos($entry, "\0") !== FALSE) {
      return FALSE;
    }
    if (str_starts_with($entry, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $entry) === 1) {
      return FALSE;
    }
    foreach (explode('/', $entry) as $segment) {
      if ($segment === '..' || $segment === '.') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether the entry sits under a known top-level prefix.
   */
  private function entryNameIsAllowed(string $entry): bool {
    foreach (self::ALLOWED_PREFIXES as $prefix) {
      if (str_ends_with($prefix, '/')) {
        if (str_starts_with($entry, $prefix)) {
          return TRUE;
        }
      }
      elseif ($entry === $prefix) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * @param list<string> $errors
   * @param list<string> $warnings
   */
  private function result(array $errors, array $warnings): array {
    return [
      'valid' => $errors === [],
      'errors' => array_values($errors),
      'warnings' => array_values($warnings),
    ];
  }

}
