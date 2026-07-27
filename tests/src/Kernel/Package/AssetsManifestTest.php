<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that assets.json correlates File entity uuids to asset bytes.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class AssetsManifestTest extends KernelTestBase {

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
   * Packages containing a file entity must carry an assets.json mapping.
   */
  public function testAssetsManifestRoundTrips(): void {
    $author = User::create(['name' => 'asset author', 'status' => 1]);
    $author->save();

    // Kernel tests' public:// stream wrapper resolves to a vfs:// path
    // that ZipArchive::addFile cannot read. Synthesize a real-disk file
    // and point the File entity at it directly.
    $realDir = sys_get_temp_dir() . '/cg-assets-mft-' . bin2hex(random_bytes(4));
    mkdir($realDir);
    $realPath = $realDir . '/assets-manifest-test.txt';
    $bytes = 'asset round-trip bytes';
    $expectedHash = hash('sha256', $bytes);
    file_put_contents($realPath, $bytes);

    $file = File::create([
      'uri' => $realPath,
      'filename' => 'assets-manifest-test.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($file);

    $output = tempnam(sys_get_temp_dir(), 'cg-assets-manifest-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'file', 'uuid' => (string) $file->uuid()]],
        outputPath: $output,
      );

      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($output);
      try {
        $manifest = $reader->getAssetsManifest();
        $this->assertNotNull($manifest, 'Package with a file entity must include assets.json.');
        $this->assertNotEmpty($manifest['assets']);

        $rows = array_column($manifest['assets'], NULL, 'file_uuid');
        $this->assertArrayHasKey((string) $file->uuid(), $rows);
        $row = $rows[(string) $file->uuid()];
        $this->assertSame($expectedHash, $row['sha256']);
        $this->assertSame($realPath, $row['uri']);
        $this->assertSame('text/plain', $row['mime']);
        $this->assertSame(strlen($bytes), $row['size']);

        $this->assertContains('assets/sha256/' . $expectedHash, $reader->listAssetPaths());
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
      if (file_exists($realPath)) {
        unlink($realPath);
      }
      if (is_dir($realDir)) {
        rmdir($realDir);
      }
    }
  }

  /**
   * Packages with no file assets may omit assets.json entirely.
   */
  public function testPackagesWithoutAssetsOmitTheManifest(): void {
    $author = User::create(['name' => 'no-asset author', 'status' => 1]);
    $author->save();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($author);

    $output = tempnam(sys_get_temp_dir(), 'cg-no-assets-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }
    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'user', 'uuid' => (string) $author->uuid()]],
        outputPath: $output,
      );
      $reader = $this->container->get(PackageReaderInterface::class);
      $reader->open($output);
      try {
        $this->assertNull($reader->getAssetsManifest(), 'No file assets should mean no assets.json.');
      } finally {
        $reader->close();
      }
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
    }
  }

}
