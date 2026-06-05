<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Config\ConfigFactoryInterface;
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
   * Maximum total uncompressed package size in bytes (default 2 GiB).
   *
   * Matches ADR 0002's stated commitment. The previous 5 GiB default
   * was an undocumented drift; aligning to the ADR keeps the
   * security posture predictable and gives operators a stable
   * baseline they can document against.
   */
  public const DEFAULT_MAX_TOTAL_BYTES = 2 * 1024 * 1024 * 1024;

  /**
   * Maximum single-entry uncompressed size in bytes (default 2 GiB).
   *
   * Pre-ZIP64 single-entry max is 4 GiB. Stay well below to keep
   * single-archive packages opening cleanly in legacy tools.
   */
  public const DEFAULT_MAX_ENTRY_BYTES = 2 * 1024 * 1024 * 1024;

  /**
   * Maximum number of entries in a single package archive.
   *
   * Zip-bomb defense: a maliciously crafted archive can contain
   * millions of empty entries — even when each is tiny, the validator
   * loop iterates them all. 50K is comfortably above any real
   * package shape we've seen (CVENT NID 83551 was ~700 entries) and
   * far below the surface that would constitute DoS.
   */
  public const DEFAULT_MAX_FILE_COUNT = 50_000;

  /**
   * Maximum allowed compression ratio per entry.
   *
   * Zip-bomb defense: an entry that claims to decompress to >1000x its
   * compressed size is almost certainly hostile. Real-world content
   * payloads top out around 20–50x for highly compressible JSON; even
   * binary files rarely exceed 4x. The cap is intentionally loose
   * enough to never reject a legitimate archive while still blocking
   * the classic 42.zip-style attack.
   */
  public const DEFAULT_MAX_COMPRESSION_RATIO = 1_000;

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
    private int $maxFileCount = self::DEFAULT_MAX_FILE_COUNT,
    private int $maxCompressionRatio = self::DEFAULT_MAX_COMPRESSION_RATIO,
  ) {
  }

  /**
   * Service factory that reads cap values from content_graph.async config.
   *
   * All four caps are config-overridable via `drush config:set`:
   *
   *   - package_max_file_count
   *   - package_max_compression_ratio
   *   - package_max_total_bytes
   *   - package_max_entry_bytes
   *
   * Empty / non-positive config values fall back to the DEFAULT_*
   * constants — that's the documented contract per
   * `content_graph.async.yml` install defaults.
   *
   * Tests can still instantiate the validator directly with explicit
   * caps for targeted scenarios; the constructor is unchanged.
   */
  public static function fromConfig(
    PackageChecksumInterface $checksum,
    ConfigFactoryInterface $configFactory,
  ): self {
    $config = $configFactory->get('content_graph.async');
    $maxFileCount = (int) $config->get('package_max_file_count');
    $maxCompressionRatio = (int) $config->get('package_max_compression_ratio');
    $maxTotalBytes = (int) $config->get('package_max_total_bytes');
    $maxEntryBytes = (int) $config->get('package_max_entry_bytes');
    return new self(
      checksum: $checksum,
      maxTotalBytes: $maxTotalBytes > 0 ? $maxTotalBytes : self::DEFAULT_MAX_TOTAL_BYTES,
      maxEntryBytes: $maxEntryBytes > 0 ? $maxEntryBytes : self::DEFAULT_MAX_ENTRY_BYTES,
      maxFileCount: $maxFileCount > 0 ? $maxFileCount : self::DEFAULT_MAX_FILE_COUNT,
      maxCompressionRatio: $maxCompressionRatio > 0 ? $maxCompressionRatio : self::DEFAULT_MAX_COMPRESSION_RATIO,
    );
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

    // Step 3.5: zip-bomb defense. Cheap checks read from the central
    // directory only — no decompression. Catches "huge file count"
    // and "hostile compression ratio" before the step 4 streaming
    // pass would burn disk/memory expanding bomb-payloads.
    if (count($entries) > $this->maxFileCount) {
      $errors[] = sprintf(
        'Package contains %d entries; exceeds max_file_count=%d (likely zip-bomb).',
        count($entries),
        $this->maxFileCount,
      );
      // Fail closed here — the central directory says too many
      // entries to even justify the rest of the validator's work.
      return $this->result($errors, $warnings);
    }
    $stats = $reader->listEntryStats();
    foreach ($stats as $entry => $stat) {
      $compressed = $stat['compressed'];
      $uncompressed = $stat['uncompressed'];
      if ($compressed <= 0) {
        // Stored entries (no compression) report compressed=0 in some
        // libraries; treat as 1 to avoid divide-by-zero. The ratio
        // check is meaningless for stored entries anyway.
        $compressed = 1;
      }
      if ($uncompressed > $compressed * $this->maxCompressionRatio) {
        $errors[] = sprintf(
          'Entry %s declares compression ratio %d:1 (uncompressed=%d, compressed=%d); refused.',
          $entry,
          (int) ($uncompressed / max(1, $compressed)),
          $uncompressed,
          $compressed,
        );
      }
    }
    if ($errors !== []) {
      // Stop before the streaming hash pass — every entry would
      // need to be decompressed, which is what we're defending
      // against.
      return $this->result($errors, $warnings);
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
    //
    // Collect File entity URIs while walking — the assets.json
    // validation pass below cross-checks each manifest row's `uri`
    // against the corresponding File entity's payload to make sure
    // the two halves agree. A mismatch between manifest and payload
    // is either tamper or builder bug; either way: refuse.
    $fileEntityUriByUuid = [];
    try {
      foreach ($reader->iterateEntities() as $entry) {
        $payload = $entry['payload'];
        foreach (['entity_type', 'uuid', 'bundle'] as $field) {
          if (!isset($payload[$field]) || $payload[$field] === '') {
            $errors[] = sprintf('Entity payload %s missing required field %s.', $entry['path'], $field);
          }
        }
        // Path-traversal defense at the entity-payload level (ADR
        // 0002 §4). Walk the payload's fields looking for `uri`
        // values and refuse any scheme outside the Drupal stream-
        // wrapper allow-list. Catches packages that try to bind
        // File entities pointing at /etc/passwd or php://filter.
        foreach ($this->collectUnsafeUris($payload) as $unsafe) {
          $errors[] = sprintf(
            'Entity payload %s carries unsafe URI %s — only public://, private://, temporary:// schemes are permitted.',
            $entry['path'],
            $unsafe,
          );
        }
        if (($payload['entity_type'] ?? '') === 'file' && isset($payload['uuid'])) {
          $uri = $payload['fields']['uri']['values'][0]['value'] ?? NULL;
          if (is_string($uri)) {
            $fileEntityUriByUuid[(string) $payload['uuid']] = $uri;
          }
        }
      }
    }
    catch (\JsonException $e) {
      $errors[] = sprintf('Entity payload JSON could not be decoded: %s', $e->getMessage());
    }

    // Step 7: validate `assets.json` rows BEFORE the applier trusts
    // them as write destinations. Without this gate, an attacker
    // with `apply content graph imports` could craft a manifest
    // pointing asset bytes at any PHP-writable filesystem path
    // (`/tmp/x`, `/var/www/...`). ADR 0002 §4 commits to
    // canonicalizing this; the entity-payload pass above covered
    // the File entity's own `uri` field but `assets.json` is a
    // separate top-level file that needs the same boundary.
    $assets = $reader->getAssetsManifest();
    if ($assets !== NULL) {
      $entryNames = array_flip($entries);
      foreach ($this->collectAssetManifestErrors($assets, $entryNames, $fileEntityUriByUuid) as $message) {
        $errors[] = $message;
      }
    }

    return $this->result($errors, $warnings);
  }

  /**
   * Validates `assets.json` row-by-row.
   *
   * Each row must:
   *   - declare `file_uuid` (non-empty string)
   *   - declare `sha256` as 64 lowercase-hex characters
   *   - declare `uri` under an asset-safe stream wrapper
   *     (`public://` or `private://`) with no traversal
   *   - reference an existing `assets/sha256/{sha256}` package entry
   *   - agree with the corresponding File entity payload's
   *     `fields.uri.values[0].value` — manifest and payload must
   *     name the same destination, otherwise the applier could be
   *     made to write bytes against a URI the planner never
   *     checked.
   *
   * @param array<string, mixed> $assets
   * @param array<string, int> $entryNames
   *   Map of archive entry name → index, used as a fast existence check.
   * @param array<string, string> $fileEntityUriByUuid
   *   File-entity payload URIs indexed by entity UUID.
   *
   * @return list<string>
   */
  private function collectAssetManifestErrors(
    array $assets,
    array $entryNames,
    array $fileEntityUriByUuid,
  ): array {
    $errors = [];
    $rows = $assets['assets'] ?? NULL;
    if ($rows === NULL) {
      // No rows is fine (e.g. content-only package).
      return $errors;
    }
    if (!is_array($rows) || !array_is_list($rows)) {
      // Strict shape: `assets` must be a JSON array (sequential
      // integer-keyed PHP list), never a map. A map shape might
      // still validate row-by-row in the loop below, but the
      // package contract is that `assets` is an ordered list and
      // we want shape drift to surface loudly rather than be
      // tolerated quietly.
      $errors[] = 'assets.json `assets` key must be a JSON array (list of asset rows).';
      return $errors;
    }
    foreach ($rows as $index => $row) {
      if (!is_array($row)) {
        $errors[] = sprintf('assets.json row %d is not an object.', $index);
        continue;
      }
      $fileUuid = (string) ($row['file_uuid'] ?? '');
      $sha256 = (string) ($row['sha256'] ?? '');
      $uri = (string) ($row['uri'] ?? '');
      $rowLabel = sprintf('assets.json row %d (file_uuid=%s)', $index, $fileUuid !== '' ? $fileUuid : '(missing)');

      if ($fileUuid === '') {
        $errors[] = sprintf('%s missing required field file_uuid.', $rowLabel);
      }
      if (preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
        $errors[] = sprintf('%s sha256 must be 64 lowercase hex characters.', $rowLabel);
        // Skip the entry-existence check when sha256 is malformed —
        // we'd just synthesize a meaningless lookup path.
        continue;
      }
      if ($uri === '') {
        $errors[] = sprintf('%s missing required field uri.', $rowLabel);
      }
      elseif (!$this->isSafeAssetUri($uri)) {
        $errors[] = sprintf(
          '%s carries unsafe destination URI %s — assets must use public:// or private:// without traversal.',
          $rowLabel,
          $uri,
        );
      }

      // Package entry must exist at the canonical path.
      $expectedEntry = 'assets/sha256/' . $sha256;
      if (!isset($entryNames[$expectedEntry])) {
        $errors[] = sprintf(
          '%s references package entry %s, but it is not present in the archive.',
          $rowLabel,
          $expectedEntry,
        );
      }

      // Cross-check manifest URI vs File entity payload URI. If the
      // File entity declares public://photos/cat.jpg but the asset
      // manifest declares private://cat.jpg, the applier (which
      // currently trusts the manifest) would write to a path the
      // planner never authorized.
      if ($fileUuid !== '' && isset($fileEntityUriByUuid[$fileUuid])) {
        $entityUri = $fileEntityUriByUuid[$fileUuid];
        if ($uri !== '' && $entityUri !== $uri) {
          $errors[] = sprintf(
            '%s declares uri %s but File entity payload declares uri %s — manifest and payload must agree.',
            $rowLabel,
            $uri,
            $entityUri,
          );
        }
      }
      elseif ($fileUuid !== '') {
        // Asset row references a file UUID with no matching File
        // entity payload in the package. Either the entity wasn't
        // included (package shouldn't have shipped the bytes) or
        // the uuid was forged. Refuse.
        $errors[] = sprintf(
          '%s references file UUID %s, but no matching File entity payload is present.',
          $rowLabel,
          $fileUuid,
        );
      }
    }
    return $errors;
  }

  /**
   * Stricter `uri` check than `isSafeUri` — used for `assets.json`
   * destination URIs only.
   *
   * Differences vs `isSafeUri`:
   *   - rejects `temporary://` (entity payload allow-list permits it,
   *     but durable file entities should not live there);
   *   - rejects entity:/http://https://internal:/mailto:/tel: schemes
   *     entirely — those are link-field shapes, not asset-write
   *     destinations;
   *   - inherits the null-byte / traversal rejection.
   */
  private function isSafeAssetUri(string $uri): bool {
    if ($uri === '' || strpos($uri, "\0") !== FALSE) {
      return FALSE;
    }
    foreach (self::SAFE_ASSET_SCHEMES as $safe) {
      if (str_starts_with($uri, $safe)) {
        $tail = substr($uri, strlen($safe));
        if (str_contains($tail, '..')) {
          return FALSE;
        }
        // Reject empty tail (`public://`) — the manifest must name a
        // real path inside the wrapper.
        if ($tail === '' || $tail === '/') {
          return FALSE;
        }
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Allow-list of stream-wrapper schemes permitted in entity URI fields.
   *
   * Anything else (file://, php://, http://, raw absolute paths) is
   * refused at apply time. These are the Drupal-canonical schemes that
   * actually map to managed asset storage.
   */
  private const SAFE_URI_SCHEMES = [
    'public://',
    'private://',
    'temporary://',
  ];

  /**
   * Stricter allow-list for `assets.json` URIs: durable file entities
   * MUST land in a managed wrapper. `temporary://` is excluded
   * because file entities pointing at temporary storage will be
   * garbage-collected on the next cleanup pass — that's a footgun,
   * not a legitimate import destination.
   *
   * If a customer legitimately needs `temporary://` imports (test
   * fixtures, ephemeral asset processing), revisit; until then the
   * narrower allow-list protects against accidental writes into a
   * scheme that doesn't match the entity's durability contract.
   */
  private const SAFE_ASSET_SCHEMES = [
    'public://',
    'private://',
  ];

  /**
   * Canonical 64-character lowercase-hex SHA-256 pattern.
   */
  private const SHA256_PATTERN = '/^[a-f0-9]{64}$/';

  /**
   * Walks a packaged payload's `uri`-keyed values and returns any unsafe ones.
   *
   * Looks at three shapes the serializer can produce a URI in:
   * 1. file/image field items: `fields.field_X.values[].uri` — though
   *    the standard shape is target_uuid; uri only appears for
   *    user-supplied display variants in some configurations.
   * 2. The File entity's own `uri` base field: `fields.uri.values[0].value`.
   * 3. Link field URIs (`fields.field_X.values[].uri`) — already
   *    canonicalized by the serializer to `entity:type/uuid:UUID`
   *    for entity refs; raw URLs pass through. Validate just the
   *    same.
   *
   * @return list<string>
   *   Unsafe URI values found in the payload.
   */
  private function collectUnsafeUris(array $payload): array {
    $unsafe = [];
    $fields = $payload['fields'] ?? [];
    if (!is_array($fields)) {
      return $unsafe;
    }
    foreach ($fields as $fieldName => $field) {
      if (!is_array($field) || !isset($field['values']) || !is_array($field['values'])) {
        continue;
      }
      foreach ($field['values'] as $item) {
        if (!is_array($item)) {
          continue;
        }
        // The File entity's `uri` field stores URI under the
        // 'value' key (string field type). Reference items store
        // the target's URI under the 'uri' key. Link items also
        // use 'uri'. Cover all three.
        $candidate = NULL;
        if ($fieldName === 'uri' && isset($item['value']) && is_string($item['value'])) {
          $candidate = $item['value'];
        }
        elseif (isset($item['uri']) && is_string($item['uri'])) {
          $candidate = $item['uri'];
        }
        if ($candidate === NULL) {
          continue;
        }
        if (!$this->isSafeUri($candidate)) {
          $unsafe[] = $candidate;
        }
      }
    }
    return $unsafe;
  }

  /**
   * Returns TRUE when the URI uses an allow-listed scheme and has no
   * traversal sequences.
   *
   * Permissive on entity: URIs (the serializer's portable link format)
   * and on http(s):// URLs (Drupal link fields' normal payloads).
   * Restrictive on file system URIs — only the three stream wrappers
   * that map to managed Drupal asset storage are allowed.
   */
  private function isSafeUri(string $uri): bool {
    if ($uri === '' || strpos($uri, "\0") !== FALSE) {
      return FALSE;
    }
    // Reject `..` segment in any URI shape — even http(s) URIs that
    // contain `/../` could be used to confuse downstream resolvers.
    if (strpos($uri, '/..') !== FALSE || str_contains($uri, '\\..')) {
      return FALSE;
    }
    // Entity reference URI (serializer's portable link format).
    if (str_starts_with($uri, 'entity:')) {
      return TRUE;
    }
    // Plain web URLs — Drupal link fields commonly store these.
    if (str_starts_with($uri, 'http://') || str_starts_with($uri, 'https://') || str_starts_with($uri, 'mailto:') || str_starts_with($uri, 'tel:') || str_starts_with($uri, 'internal:')) {
      return TRUE;
    }
    // Stream wrappers — restrict to the three managed-storage schemes.
    foreach (self::SAFE_URI_SCHEMES as $safe) {
      if (str_starts_with($uri, $safe)) {
        // Once inside a stream wrapper, no traversal allowed in the
        // path segment either.
        $tail = substr($uri, strlen($safe));
        if (str_contains($tail, '..')) {
          return FALSE;
        }
        return TRUE;
      }
    }
    // Everything else (file://, php://, expect://, data://, absolute
    // paths starting with `/`, drive letters) → unsafe.
    return FALSE;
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
