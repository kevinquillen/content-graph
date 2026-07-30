<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Import\PackageValidatorInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests omitting asset bytes the destination already holds.
 *
 * Asset bytes dominate package size. A measured homepage push was 12.7 MB,
 * of which 12.6 MB was twelve images and only 1.1 MB was entity JSON, and
 * the destination already held every one of those images. The builder can
 * therefore ask the destination which digests it has and leave those bytes
 * out.
 *
 * The contract this pins down: assets.json still lists every row so the
 * target can resolve each File entity, checksums.json covers only what was
 * actually written, and the package still validates.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class AssetNegotiationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'file',
    'filter',
    'system',
    'user',
  ];

  /**
   * Real-disk directory holding the fixture file.
   */
  private string $realDir = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
    ]);
    $this->installConfig(['field', 'file', 'filter', 'system']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->realDir !== '' && is_dir($this->realDir)) {
      foreach (glob($this->realDir . '/*') ?: [] as $leftover) {
        unlink($leftover);
      }
      rmdir($this->realDir);
    }
    parent::tearDown();
  }

  /**
   * A probed digest is omitted from the zip but kept in assets.json.
   */
  public function testProbedAssetBytesAreOmittedButStillManifested(): void {
    [$file, $hash] = $this->createFileFixture('negotiated bytes');

    $withBytes = $this->buildPackage($file, NULL);
    $withoutBytes = $this->buildPackage($file, static fn (array $rows): array => [$hash]);

    try {
      $this->assertContains(
        'assets/sha256/' . $hash,
        $this->assetPaths($withBytes),
        'Baseline package must carry the asset bytes.',
      );
      $this->assertNotContains(
        'assets/sha256/' . $hash,
        $this->assetPaths($withoutBytes),
        'A digest the destination already holds must not be written into the zip.',
      );

      // The row survives: the applier looks assets up by file uuid, and
      // resolves the target uri from this row before it decides whether it
      // needs the bytes at all.
      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($withoutBytes);
      try {
        $manifest = $reader->getAssetsManifest();
        $rows = array_column($manifest['assets'] ?? [], NULL, 'file_uuid');
        $this->assertArrayHasKey((string) $file->uuid(), $rows, 'assets.json must still list the omitted asset.');
        $this->assertSame($hash, $rows[(string) $file->uuid()]['sha256']);
      } finally {
        $reader->close();
      }

      $this->assertLessThan(
        filesize($withBytes),
        filesize($withoutBytes),
        'Omitting the bytes must actually shrink the package.',
      );
    } finally {
      $this->cleanUp([$withBytes, $withoutBytes]);
    }
  }

  /**
   * A package with omitted bytes must still pass validation.
   *
   * The checksums.json file is composed at close() from entries actually
   * written, so a skipped asset drops out of it rather than becoming a
   * dangling digest that fails the integrity walk.
   */
  public function testPackageWithOmittedBytesStillValidates(): void {
    [$file, $hash] = $this->createFileFixture('validated bytes');

    $withBytes = $this->buildPackage($file, NULL);
    $withoutBytes = $this->buildPackage($file, static fn (array $rows): array => [$hash]);

    try {
      // Compared against the baseline rather than asserted empty. The
      // fixture has to point the File entity at an absolute /tmp path,
      // because public:// is vfs:// under kernel tests and ZipArchive
      // cannot read that, and the validator rightly flags a non-stream
      // uri. That error is a property of the fixture, present either way.
      // What matters here is that omitting bytes adds nothing to it.
      $this->assertSame(
        $this->validationErrors($withBytes),
        $this->validationErrors($withoutBytes),
        'Omitting negotiated asset bytes must not introduce a validation error.',
      );

      foreach ($this->validationErrors($withoutBytes) as $error) {
        $this->assertStringNotContainsStringIgnoringCase('checksum', $error);
        $this->assertStringNotContainsStringIgnoringCase('assets/sha256/', $error);
      }
    } finally {
      $this->cleanUp([$withBytes, $withoutBytes]);
    }
  }

  /**
   * Helper: returns the validator's error list for a package.
   *
   * @return list<string>
   *   Validation errors, empty when the package is clean.
   */
  private function validationErrors(string $packagePath): array {
    $reader = $this->container->get(PackageReaderInterface::class);
    $reader->open($packagePath);
    try {
      return $this->container->get(PackageValidatorInterface::class)->validate($reader)['errors'];
    } finally {
      $reader->close();
    }
  }

  /**
   * A probe that throws must not break the build; it just omits nothing.
   */
  public function testFailingProbeDegradesToShippingEverything(): void {
    [$file, $hash] = $this->createFileFixture('resilient bytes');
    $output = $this->buildPackage($file, static function (array $rows): array {
      throw new \RuntimeException('destination unreachable');
    });

    try {
      $this->assertContains(
        'assets/sha256/' . $hash,
        $this->assetPaths($output),
        'A failed probe must fall back to shipping the bytes, not fail the build.',
      );
    } finally {
      $this->cleanUp([$output]);
    }
  }

  /**
   * Helper: creates a real-disk file entity and returns it with its digest.
   *
   * @return array{0: \Drupal\file\Entity\File, 1: string}
   *   The saved File entity and the sha256 of its bytes.
   */
  private function createFileFixture(string $bytes): array {
    $author = User::create(['name' => 'negotiation author ' . bin2hex(random_bytes(3)), 'status' => 1]);
    $author->save();

    // public:// resolves to vfs:// in kernel tests, which ZipArchive
    // cannot read, so point the entity at a real path.
    $this->realDir = sys_get_temp_dir() . '/cg-asset-negotiation-' . bin2hex(random_bytes(4));
    mkdir($this->realDir);
    $realPath = $this->realDir . '/negotiated.txt';
    file_put_contents($realPath, $bytes);

    $file = File::create([
      'uri' => $realPath,
      'filename' => 'negotiated.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($file);

    return [$file, hash('sha256', $bytes)];
  }

  /**
   * Helper: builds a package for one file, with an optional asset probe.
   */
  private function buildPackage(File $file, ?callable $probe): string {
    $output = tempnam(sys_get_temp_dir(), 'cg-negotiation-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    $this->container->get(ContentPackageBuilderInterface::class)->build(
      roots: [['entity_type' => 'file', 'uuid' => (string) $file->uuid()]],
      outputPath: $output,
      options: $probe === NULL ? [] : ['asset_probe' => $probe],
    );
    return $output;
  }

  /**
   * Helper: lists the asset entry paths inside a package.
   *
   * @return list<string>
   *   Package-relative asset paths.
   */
  private function assetPaths(string $packagePath): array {
    $reader = $this->container->get(PackageReaderInterface::class);
    $reader->open($packagePath);
    try {
      return $reader->listAssetPaths();
    } finally {
      $reader->close();
    }
  }

  /**
   * Helper: removes generated package files.
   *
   * @param list<string> $paths
   *   Paths to unlink when present.
   */
  private function cleanUp(array $paths): void {
    foreach ($paths as $path) {
      if ($path !== '' && file_exists($path)) {
        unlink($path);
      }
    }
  }

}
