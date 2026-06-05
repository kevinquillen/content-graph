<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\PackageValidator;
use Drupal\content_graph\Import\PackageValidatorInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests PackageValidator across good and tampered packages.
 */
#[Group('content_graph')]
final class PackageValidatorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
  }

  /**
   * A package produced by the builder must pass validation cleanly.
   */
  public function testValidPackagePasses(): void {
    $path = $this->buildPackage();
    try {
      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertTrue($result['valid'], 'Builder output must validate. Errors: ' . implode(' | ', $result['errors']));
        $this->assertSame([], $result['errors']);
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Mutating an entity payload after the fact must surface as a checksum error.
   */
  public function testChecksumMismatchAfterTamperFailsValidation(): void {
    $path = $this->buildPackage();
    try {
      // Tamper: rewrite one entity payload with extra bytes, leaving the
      // checksums.json untouched. A faithful validator must catch it.
      $tampered = $this->rewriteFirstEntityEntry($path);
      $this->assertTrue($tampered, 'Test fixture must have at least one entity entry to tamper.');

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'Checksum mismatch'),
        ));
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * An entry name with `..` must be rejected as unsafe.
   */
  public function testPathTraversalEntryIsRejected(): void {
    $path = $this->buildPackage();
    try {
      // Plant an entry with a traversal sequence in the name.
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $zip->addFromString('entities/../escape.json', '{"entity_type":"node","uuid":"x","bundle":"article"}');
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'unsafe entry name'),
        ));
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * An entity payload missing required fields is flagged.
   */
  public function testEntityPayloadMissingFieldFails(): void {
    $path = $this->buildPackage();
    try {
      // Replace one entity payload with one missing `bundle`.
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $entityEntries = $this->collectEntityEntries($zip);
      $this->assertNotEmpty($entityEntries);
      $target = $entityEntries[0];
      $bad = json_encode([
        'entity_type' => 'node',
        'uuid' => 'abc',
        // Bundle deliberately omitted.
      ]);
      $zip->deleteName($target);
      $zip->addFromString($target, $bad);
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Zip-bomb defense: refuses an archive declaring an absurd
   * compression ratio without ever extracting it.
   *
   * ADR 0002 §3 commitment. Uses an explicit low max-ratio of 10
   * with a moderately compressible payload so the test doesn't
   * depend on PHP's exact zlib efficiency.
   */
  public function testZipBombHighCompressionRatioIsRejected(): void {
    $path = $this->buildPackage();
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      // Highly compressible payload: 100K of zeros deflates to <1K,
      // a >100:1 ratio. Comfortably above our test threshold of 10.
      $bomb = str_repeat("\x00", 100_000);
      $zip->addFromString('assets/sha256/bombbombbombbombbombbombbombbombbombbombbombbombbombbombbombbomb', $bomb);
      $zip->close();

      $validator = new PackageValidator(
        checksum: $this->container->get(\Drupal\content_graph\Package\PackageChecksumInterface::class),
        maxTotalBytes: PackageValidator::DEFAULT_MAX_TOTAL_BYTES,
        maxEntryBytes: PackageValidator::DEFAULT_MAX_ENTRY_BYTES,
        maxFileCount: PackageValidator::DEFAULT_MAX_FILE_COUNT,
        maxCompressionRatio: 10,
      );

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $validator->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(
          array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'compression ratio')),
          'High-ratio entry must be rejected before extraction.',
        );
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Zip-bomb defense: refuses an archive with too many entries.
   */
  public function testZipBombHighFileCountIsRejected(): void {
    $path = $this->buildPackage();
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      // Add 200 garbage entries to push past our test threshold of 50.
      // Each entry needs a unique name (zip dedups by name).
      for ($i = 0; $i < 200; $i++) {
        $hash = str_pad(dechex($i), 64, '0', STR_PAD_LEFT);
        $zip->addFromString('assets/sha256/' . $hash, 'x');
      }
      $zip->close();

      $validator = new PackageValidator(
        checksum: $this->container->get(\Drupal\content_graph\Package\PackageChecksumInterface::class),
        maxTotalBytes: PackageValidator::DEFAULT_MAX_TOTAL_BYTES,
        maxEntryBytes: PackageValidator::DEFAULT_MAX_ENTRY_BYTES,
        maxFileCount: 50,
        maxCompressionRatio: PackageValidator::DEFAULT_MAX_COMPRESSION_RATIO,
      );

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $validator->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(
          array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'max_file_count')),
          'Excessive entry count must be rejected.',
        );
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * File-system URI with `..` segment in an entity payload is rejected.
   *
   * ADR 0002 §4 commitment — path traversal defense at the entity
   * payload level. A malicious package whose File entity points at
   * `private://../../etc/passwd` would otherwise be applied with the
   * traversal still in the URI.
   */
  public function testEntityPayloadWithTraversalUriIsRejected(): void {
    $path = $this->buildPackage();
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      // Plant a fake file-entity payload with a malicious URI.
      $bad = json_encode([
        'entity_type' => 'file',
        'uuid' => 'malicious-uuid',
        'bundle' => 'file',
        'fields' => [
          'uri' => [
            'type' => 'uri',
            'values' => [
              ['value' => 'private://../../etc/passwd'],
            ],
          ],
        ],
      ]);
      $zip->addFromString('entities/file/malicious.json', $bad);
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(
          array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'unsafe URI')),
          'Traversal URI must surface as an unsafe-URI error.',
        );
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Disallowed URI scheme (e.g. php://) in an entity payload is rejected.
   */
  public function testEntityPayloadWithUnsafeSchemeIsRejected(): void {
    $path = $this->buildPackage();
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $bad = json_encode([
        'entity_type' => 'file',
        'uuid' => 'php-filter-uuid',
        'bundle' => 'file',
        'fields' => [
          'uri' => [
            'type' => 'uri',
            'values' => [['value' => 'php://filter/convert.base64-encode/resource=/etc/passwd']],
          ],
        ],
      ]);
      $zip->addFromString('entities/file/phpfilter.json', $bad);
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty(
          array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'unsafe URI')),
        );
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * `assets.json` URIs that name absolute filesystem paths are
   * rejected — even with the validator bypassed, the applier would
   * happily write to `/tmp/...` or `/var/www/...`. This is the
   * primary fix for Codex finding #1: assets.json was untrusted
   * input until this commit.
   */
  public function testAssetManifestRejectsAbsoluteFilesystemPath(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: '/tmp/payload.txt');
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'unsafe destination URI'),
        ),
        'Expected an unsafe-destination-URI error for /tmp/payload.txt. Got: ' . implode(' | ', $result['errors']),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * Traversal sequences inside an allowed stream wrapper are rejected.
   */
  public function testAssetManifestRejectsTraversalInsideWrapper(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: 'private://../../escape.txt');
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'unsafe destination URI'),
        ),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * `php://` and other dangerous PHP stream wrappers are rejected.
   */
  public function testAssetManifestRejectsPhpStreamWrapper(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: 'php://filter/convert.base64-encode/resource=/etc/passwd');
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'unsafe destination URI'),
        ),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * `file://` URLs are rejected — they're not Drupal stream wrappers,
   * just an HTTP-shaped path to arbitrary local filesystem.
   */
  public function testAssetManifestRejectsFileScheme(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: 'file:///etc/passwd');
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
    } finally {
      @unlink($path);
    }
  }

  /**
   * `temporary://` is *not* in the asset allow-list — durable file
   * entities don't belong in a wrapper that gets garbage-collected.
   */
  public function testAssetManifestRejectsTemporaryScheme(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: 'temporary://foo.txt');
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'temporary://')
            || str_contains($e, 'unsafe destination URI'),
        ),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * sha256 outside the 64-lowercase-hex canonical shape is rejected.
   * Uppercase / wrong length / non-hex chars all qualify.
   */
  public function testAssetManifestRejectsMalformedSha256(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: 'public://ok.txt', sha256: 'NOT-A-VALID-SHA');
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'sha256 must be 64 lowercase hex'),
        ),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * The asset row's `uri` must agree with its File entity payload's
   * own `uri` field. A mismatch means the manifest and payload
   * disagree on the destination, which would let an attacker
   * stage one URI for the planner to authorize and another URI
   * for the applier to actually write to.
   */
  public function testAssetManifestUriMustMatchFileEntityPayload(): void {
    $path = $this->buildPackage();
    try {
      // File entity payload says `public://from-payload.txt`,
      // assets.json row says `public://different.txt`.
      $this->injectAsset(
        $path,
        uri: 'public://different.txt',
        fileEntityUri: 'public://from-payload.txt',
      );
      $result = $this->validatePackage($path);
      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'manifest and payload must agree'),
        ),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * Valid assets.json rows pass the new validation pass cleanly.
   * Sanity-check that the gate isn't a false positive.
   */
  public function testValidAssetManifestPasses(): void {
    $path = $this->buildPackage();
    try {
      $this->injectAsset($path, uri: 'public://photos/cat.jpg');
      $result = $this->validatePackage($path);
      // Filter to just assets-related errors (other validator passes
      // may report unrelated issues if the synthetic data trips
      // checksum or shape checks — they shouldn't, but isolate the
      // assertion to the surface this test cares about).
      $assetsErrors = array_filter(
        $result['errors'],
        static fn (string $e): bool => str_contains($e, 'assets.json'),
      );
      $this->assertSame(
        [],
        array_values($assetsErrors),
        'Expected no assets.json errors. Got: ' . implode(' | ', $assetsErrors),
      );
    } finally {
      @unlink($path);
    }
  }

  /**
   * Runs the validator against a package on disk; returns the
   * result array. Centralizes the open/close ceremony so individual
   * tests stay focused on the input mutation + assertion.
   *
   * @return array{valid: bool, errors: list<string>, warnings: list<string>}
   */
  private function validatePackage(string $path): array {
    $reader = $this->container->get(PackageReaderInterface::class);
    $reader->open($path);
    try {
      return $this->container->get(PackageValidatorInterface::class)->validate($reader);
    }
    finally {
      $reader->close();
    }
  }

  /**
   * Injects a synthetic asset row, matching File entity payload,
   * asset bytes, and updated checksums into an existing valid
   * package. Per-test mutations pass overrides to exercise the
   * specific rejection path being tested.
   *
   * @param string $path
   *   Package zip path.
   * @param string $uri
   *   `assets.json` row URI (the destination the applier would
   *   write to).
   * @param string|null $sha256
   *   Override the manifest row's sha256 (e.g. malformed values).
   *   When NULL, the helper computes a real hash of synthetic bytes.
   * @param string|null $fileEntityUri
   *   The File entity payload's own `uri` value. Defaults to $uri
   *   so manifest and payload agree; passing a different value
   *   exercises the cross-check mismatch path.
   */
  private function injectAsset(
    string $path,
    string $uri,
    ?string $sha256 = NULL,
    ?string $fileEntityUri = NULL,
  ): void {
    $bytes = 'synthetic asset bytes for validator coverage';
    $realSha = hash('sha256', $bytes);
    // Manifest sha (what the row claims) may be a malformed
    // placeholder; entry path is keyed off the same value so the
    // entry-existence check still fires when sha is malformed.
    $manifestSha = $sha256 ?? $realSha;
    $fileUuid = '11111111-1111-4111-8111-111111111111';

    $manifest = ['assets' => [
      [
        'file_uuid' => $fileUuid,
        'sha256' => $manifestSha,
        'size' => strlen($bytes),
        'mime' => 'text/plain',
        'filename' => 'synth.txt',
        'uri' => $uri,
      ],
    ]];
    $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES);

    $fileEntity = [
      'entity_type' => 'file',
      'uuid' => $fileUuid,
      'bundle' => 'file',
      'fields' => [
        'uri' => [
          'type' => 'uri',
          'values' => [['value' => $fileEntityUri ?? $uri]],
        ],
      ],
    ];
    $fileEntityJson = json_encode($fileEntity, JSON_UNESCAPED_SLASHES);
    $fileEntityEntry = 'entities/file/' . $fileUuid . '.json';
    $assetEntry = 'assets/sha256/' . $realSha;

    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path) === TRUE);

    // Insert / replace each entry.
    if ($zip->locateName('assets.json') !== FALSE) {
      $zip->deleteName('assets.json');
    }
    $zip->addFromString('assets.json', $manifestJson);

    if ($zip->locateName($fileEntityEntry) !== FALSE) {
      $zip->deleteName($fileEntityEntry);
    }
    $zip->addFromString($fileEntityEntry, $fileEntityJson);

    if ($zip->locateName($assetEntry) !== FALSE) {
      $zip->deleteName($assetEntry);
    }
    $zip->addFromString($assetEntry, $bytes);

    // Rewrite checksums.json to include the inserted entries —
    // PackageValidator verifies every entry against this map and
    // would otherwise short-circuit at the checksum step.
    $checksumsRaw = (string) $zip->getFromName('checksums.json');
    $checksums = json_decode($checksumsRaw, TRUE) ?: ['algorithm' => 'sha256', 'files' => []];
    $checksums['files']['assets.json'] = hash('sha256', $manifestJson);
    $checksums['files'][$fileEntityEntry] = hash('sha256', $fileEntityJson);
    $checksums['files'][$assetEntry] = $realSha;
    $newChecksumsJson = json_encode($checksums, JSON_UNESCAPED_SLASHES);
    $zip->deleteName('checksums.json');
    $zip->addFromString('checksums.json', $newChecksumsJson);

    $zip->close();
  }

  /**
   * Builds a small valid package and returns its path.
   */
  private function buildPackage(): string {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $author = User::create(['name' => 'val author', 'status' => 1]);
    $author->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'val node',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($node);

    $output = tempnam(sys_get_temp_dir(), 'cg-val-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'node', 'uuid' => $node->uuid()]],
      outputPath: $output,
    );
    return $output;
  }

  /**
   * Appends garbage bytes to the first entity entry; returns TRUE on success.
   */
  private function rewriteFirstEntityEntry(string $path): bool {
    $zip = new \ZipArchive();
    if ($zip->open($path) !== TRUE) {
      return FALSE;
    }
    $target = NULL;
    foreach ($this->collectEntityEntries($zip) as $name) {
      $target = $name;
      break;
    }
    if ($target === NULL) {
      $zip->close();
      return FALSE;
    }
    $original = $zip->getFromName($target);
    $zip->deleteName($target);
    $zip->addFromString($target, $original . ' /* tampered */');
    $zip->close();
    return TRUE;
  }

  /**
   * @return list<string>
   */
  private function collectEntityEntries(\ZipArchive $zip): array {
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $n = $zip->getNameIndex($i);
      if ($n !== FALSE && str_starts_with($n, 'entities/') && str_ends_with($n, '.json')) {
        $names[] = $n;
      }
    }
    return $names;
  }

}
