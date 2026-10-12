<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Package\PackageChecksumInterface;
use Drupal\content_graph\Import\PackageValidator;
use Drupal\content_graph\Import\PackageValidatorInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph\Package\ZipPackageReader;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests PackageValidator across good and tampered packages.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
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
   * A tampered assets.json destination fails through validate() itself.
   *
   * The rule is unit-tested directly, but that reaches the private helper
   * by reflection and so proves only that the rule works, not that
   * validate() ever calls it. Deleting the call would leave every unit
   * test green. This pins the whole call path: package in, error out.
   */
  public function testTamperedAssetManifestUriIsRejectedByValidate(): void {
    $path = $this->buildPackage();
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $zip->addFromString('assets.json', json_encode([
        'assets' => [[
          'file_uuid' => 'aaaaaaaa-1111-4222-8333-444444444444',
          // The destination the applier would write to.
          'uri' => '/var/www/html/docroot/index.php',
          'sha256' => str_repeat('a', 64),
        ],
        ],
      ]));
      $zip->close();

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);

        $this->assertFalse($result['valid'], 'A package naming an unsafe asset destination is not valid.');
        $this->assertNotEmpty(array_filter(
          $result['errors'],
          static fn (string $e): bool => str_contains($e, 'unsafe or missing destination uri'),
        ), 'Errors were: ' . implode(' | ', $result['errors']));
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
   * Refuses an archive that declares an absurd compression ratio.
   *
   * Zip-bomb defense: the archive is rejected without ever extracting
   * it. ADR 0002 §3 commitment. Uses an explicit low max-ratio of 10
   * with a moderately compressible payload so the test doesn't depend
   * on PHP's exact zlib efficiency.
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
        checksum: $this->container->get(PackageChecksumInterface::class),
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
   * An entity payload over the reader's cap is a validation error, not a crash.
   *
   * The reader refuses it from the central directory, and the validator
   * has to turn that into one more error on the report: an exception
   * escaping validate() would abort the job with nothing an operator can
   * read. The payload is random so its ratio stays well under the
   * compression check, which would otherwise refuse it first.
   */
  public function testOversizedEntityPayloadIsReportedAsAnError(): void {
    $path = $this->buildPackage();
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path) === TRUE);
      $zip->addFromString('entities/node/zzzz-oversized.json', base64_encode(random_bytes(48 * 1024)));
      $zip->close();

      $reader = new ZipPackageReader(maxEntityFileBytes: 16 * 1024);
      $reader->open($path);
      try {
        $result = $this->container->get(PackageValidatorInterface::class)->validate($reader);
      }
      finally {
        $reader->close();
      }

      $this->assertFalse($result['valid']);
      $this->assertNotEmpty(
        array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'entities/node/zzzz-oversized.json declares')),
        'The oversized payload must be named in the report.',
      );
    }
    finally {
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
        checksum: $this->container->get(PackageChecksumInterface::class),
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
   * Collects the entity entry paths contained in the archive.
   *
   * @return list<string>
   *   The entity entry file names inside the package archive.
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
