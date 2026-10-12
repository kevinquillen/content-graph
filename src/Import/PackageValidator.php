<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\content_graph\Package\PackageChecksumInterface;
use Drupal\content_graph\Package\PackageEntryTooLargeException;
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
   * Lets operators tune `package_max_file_count` and
   * `package_max_compression_ratio` via `drush config:set` without
   * editing service definitions. Tests can still instantiate the
   * validator directly with explicit caps for targeted scenarios.
   */
  public static function fromConfig(
    PackageChecksumInterface $checksum,
    ConfigFactoryInterface $configFactory,
  ): self {
    $config = $configFactory->get('content_graph.async');
    $maxFileCount = (int) $config->get('package_max_file_count');
    $maxCompressionRatio = (int) $config->get('package_max_compression_ratio');
    return new self(
      checksum: $checksum,
      maxTotalBytes: self::DEFAULT_MAX_TOTAL_BYTES,
      maxEntryBytes: self::DEFAULT_MAX_ENTRY_BYTES,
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
      }

      // Step 7: the asset manifest itself. AssetApplier writes to the uri
      // from this file rather than from any entity payload, so until now
      // the single value deciding where bytes land was never validated.
      foreach ($this->validateAssetsManifest($reader->getAssetsManifest()) as $problem) {
        $errors[] = $problem;
      }
    }
    catch (\JsonException $e) {
      $errors[] = sprintf('Entity payload JSON could not be decoded: %s', $e->getMessage());
    }
    catch (PackageEntryTooLargeException $e) {
      $errors[] = $e->getMessage();
    }

    return $this->result($errors, $warnings);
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
        $storageUri = FALSE;
        if ($fieldName === 'uri' && isset($item['value']) && is_string($item['value'])) {
          $candidate = $item['value'];
          // A File entity's `uri` names where its bytes live, so it must
          // be a managed stream. The link-field rules below allow http,
          // mailto and friends, which are right for a link and wrong
          // here: a File row carrying `https://…` would validate and then
          // produce an entity pointing at storage that does not exist.
          $storageUri = ($payload['entity_type'] ?? NULL) === 'file';
        }
        elseif (isset($item['uri']) && is_string($item['uri'])) {
          $candidate = $item['uri'];
        }
        if ($candidate === NULL) {
          continue;
        }
        $ok = $storageUri ? $this->isSafeStorageUri($candidate) : $this->isSafeUri($candidate);
        if (!$ok) {
          $unsafe[] = $candidate;
        }
      }
    }
    return $unsafe;
  }

  /**
   * Checks a uri that names where bytes are stored.
   *
   * Stricter than isSafeUri(), which is permissive about http, mailto and
   * internal because link fields legitimately hold those. A File entity's
   * uri and an assets.json destination both name storage, so only the
   * managed stream wrappers are acceptable.
   *
   * @param string $uri
   *   The uri to check.
   *
   * @return bool
   *   TRUE when it names a location inside managed asset storage.
   */
  private function isSafeStorageUri(string $uri): bool {
    if ($uri === '' || strpos($uri, "\0") !== FALSE) {
      return FALSE;
    }
    if (strpos($uri, '/..') !== FALSE || str_contains($uri, '\\..')) {
      return FALSE;
    }
    foreach (self::SAFE_URI_SCHEMES as $scheme) {
      if (str_starts_with($uri, $scheme)) {
        // Reject a bare scheme with no target, which resolves to the
        // wrapper root rather than to a file.
        return strlen($uri) > strlen($scheme);
      }
    }
    return FALSE;
  }

  /**
   * Validates the rows in assets.json.
   *
   * These were not checked at all. Validation walked entity payloads,
   * but AssetApplier writes to the uri from *this* manifest, so the one
   * value that decides where bytes land was the one value never
   * inspected. The applier refuses a bad destination at write time, so
   * this is defence in depth rather than the only guard, but a malformed
   * or tampered manifest should be rejected when the package is
   * validated rather than surfacing partway through an apply.
   *
   * @param array|null $manifest
   *   The decoded assets.json, or NULL when the package carries none.
   *
   * @return list<string>
   *   Human-readable problems, empty when the manifest is acceptable.
   */
  private function validateAssetsManifest(?array $manifest): array {
    if ($manifest === NULL) {
      return [];
    }
    $rows = $manifest['assets'] ?? NULL;
    if (!is_array($rows)) {
      return ['assets.json is present but its "assets" key is missing or not a list.'];
    }
    $errors = [];
    $seenUuids = [];
    foreach ($rows as $index => $row) {
      if (!is_array($row)) {
        $errors[] = sprintf('assets.json row %s is not an object.', (string) $index);
        continue;
      }
      $uri = $row['uri'] ?? NULL;
      if (!is_string($uri) || !$this->isSafeStorageUri($uri)) {
        $errors[] = sprintf(
          'assets.json row %s has an unsafe or missing destination uri.',
          (string) $index,
        );
      }
      $sha = $row['sha256'] ?? NULL;
      if (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1) {
        $errors[] = sprintf(
          'assets.json row %s has a missing or malformed sha256.',
          (string) $index,
        );
      }
      $uuid = $row['file_uuid'] ?? NULL;
      if (!is_string($uuid) || $uuid === '') {
        $errors[] = sprintf('assets.json row %s has no file_uuid.', (string) $index);
      }
      elseif (isset($seenUuids[$uuid])) {
        // Ambiguous rather than merely untidy. AssetApplier takes the
        // first matching row, while a File entity's own uri comes from
        // its payload and not from here, so a second row for the same
        // uuid can land the bytes at a different destination and still
        // report success, leaving the entity pointing at nothing. Which
        // row wins would depend on manifest order.
        $errors[] = sprintf(
          'assets.json rows %s and %s both claim file_uuid %s; a file may appear once.',
          (string) $seenUuids[$uuid],
          (string) $index,
          $uuid,
        );
      }
      else {
        $seenUuids[$uuid] = $index;
      }
    }
    return $errors;
  }

  /**
   * Checks that a URI uses an allow-listed scheme without traversal.
   *
   * Permissive on entity: URIs (the serializer's portable link format)
   * and on http(s):// URLs (Drupal link fields' normal payloads), because
   * link fields legitimately carry them. For a uri naming storage rather
   * than a link, isSafeStorageUri() applies instead.
   *
   * @param string $uri
   *   The uri to check.
   *
   * @return bool
   *   TRUE when the scheme is allow-listed and the uri has no traversal.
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
   * Assembles the validation result array.
   *
   * @param list<string> $errors
   *   Collected blocking errors.
   * @param list<string> $warnings
   *   Collected non-blocking warnings.
   */
  private function result(array $errors, array $warnings): array {
    return [
      'valid' => $errors === [],
      'errors' => array_values($errors),
      'warnings' => array_values($warnings),
    ];
  }

}
