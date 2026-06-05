<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\AssetApplierInterface;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * End-to-end test: package a File entity with bytes, wipe, apply, verify.
 */
#[Group('content_graph')]
final class AssetTransferTest extends KernelTestBase {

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

  private string $privateRealDir = '';

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // private:// must be configured before any service that touches
    // the filesystem is resolved. File entities under content_graph
    // imports MUST land in a managed wrapper (per ADR 0002 §4 +
    // PackageValidator::SAFE_ASSET_SCHEMES); `temporary://` is
    // excluded from the asset allow-list because durable file
    // entities shouldn't be garbage-collected on the next cleanup.
    //
    // Use a real sys_get_temp_dir() path rather than $this->siteDirectory.
    // The default kernel-test site directory routes through vfsstream,
    // which ZipArchive::addFile() can't read — the package builder
    // would error trying to add a vfs://root/... path. Real disk
    // keeps the asset round-trip path testable.
    $this->privateRealDir = sys_get_temp_dir() . '/cg-asset-test-' . bin2hex(random_bytes(6));
    if (!is_dir($this->privateRealDir)) {
      mkdir($this->privateRealDir, 0775, TRUE);
    }
    $this->setSetting('file_private_path', $this->privateRealDir);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->privateRealDir !== '' && is_dir($this->privateRealDir)) {
      foreach (glob($this->privateRealDir . '/*') ?: [] as $f) {
        @unlink($f);
      }
      @rmdir($this->privateRealDir);
    }
    parent::tearDown();
  }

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
   * Bytes from the package land on the target filesystem at the packaged uri.
   */
  public function testAssetBytesRoundTripToTarget(): void {
    $author = User::create(['name' => 'asset xfer author', 'status' => 1]);
    $author->save();

    // Use `private://` for the File entity URI. PackageValidator's
    // asset allow-list permits public:// and private:// only —
    // durable file entities don't belong in `temporary://` because
    // the next cleanup pass would garbage-collect their backing
    // bytes.
    $fileSystem = $this->container->get('file_system');
    $stableName = 'imported-' . bin2hex(random_bytes(4)) . '.txt';
    $sourceUri = 'private://' . $stableName;
    $bytes = 'asset bytes that round-trip through the package';
    $expectedHash = hash('sha256', $bytes);
    file_put_contents($sourceUri, $bytes);
    $sourcePath = $fileSystem->realpath($sourceUri);

    $file = File::create([
      'uri' => $sourceUri,
      'filename' => $stableName,
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();
    $fileUuid = (string) $file->uuid();

    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($file);

    $output = tempnam(sys_get_temp_dir(), 'cg-xfer-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'file', 'uuid' => $fileUuid]],
        outputPath: $output,
        // private:// assets are skipped by default; opt in for the
        // round-trip path the test is exercising.
        options: ['include_private' => TRUE],
      );

      // Wipe target-side state so the apply has to recreate everything.
      $file->delete();
      $author->delete();
      @unlink($sourcePath);

      $report = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($report->started);
      $this->assertTrue($report->completed, sprintf('Apply should complete: %s', $report->abortReason ?? '(none)'));
      $this->assertEmpty($report->warnings, 'No asset warnings expected; got: ' . implode(' | ', $report->warnings));

      $matches = $this->container->get('entity_type.manager')
        ->getStorage('file')
        ->loadByProperties(['uuid' => $fileUuid]);
      $this->assertNotEmpty($matches, 'File entity must be recreated.');
      $reloaded = reset($matches);
      $this->assertSame($sourceUri, (string) $reloaded->getFileUri());

      $reappliedPath = $fileSystem->realpath($sourceUri);
      $this->assertFileExists($reappliedPath, 'Asset bytes must be written to the target filesystem.');
      $this->assertSame($expectedHash, hash_file('sha256', $reappliedPath), 'Extracted bytes must match the packaged sha256.');
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
      $reappliedPath = $fileSystem->realpath($sourceUri);
      if ($reappliedPath && file_exists($reappliedPath)) {
        @unlink($reappliedPath);
      }
    }
  }

  /**
   * Defense-in-depth: even if `PackageValidator` is bypassed, the
   * applier refuses to write to absolute filesystem paths. Codex
   * finding #1 explicitly requested this second line of defense
   * because the validator runs at the package boundary but the
   * applier could be called from a different entry point.
   */
  public function testApplierRefusesAbsolutePathDestination(): void {
    $applier = $this->container->get(AssetApplierInterface::class);
    $reader = $this->container->get(PackageReaderInterface::class);

    $manifest = ['assets' => [[
      'file_uuid' => 'deadbeef-dead-beef-dead-beefdeadbeef',
      // sha256 doesn't matter — applier should refuse before reaching
      // it. Use a real-shape value so we know we're testing the URI
      // gate, not the sha pattern gate.
      'sha256' => str_repeat('a', 64),
      'size' => 4,
      'mime' => 'text/plain',
      'filename' => 'evil.txt',
      'uri' => '/tmp/cg-evil.txt',
    ]]];

    $result = $applier->apply(
      'deadbeef-dead-beef-dead-beefdeadbeef',
      $manifest,
      $reader,
    );
    $this->assertFalse($result->success);
    $this->assertStringContainsString(
      'only public:// / private:// without traversal',
      (string) $result->errorMessage,
    );
    // The absolute path must not exist on disk after the refused apply.
    $this->assertFileDoesNotExist('/tmp/cg-evil.txt');
  }

  /**
   * Defense in depth: applier refuses `temporary://` even though the
   * stream wrapper exists on the destination. Mirrors the validator's
   * narrower asset allow-list.
   */
  public function testApplierRefusesTemporarySchemeDestination(): void {
    $applier = $this->container->get(AssetApplierInterface::class);
    $reader = $this->container->get(PackageReaderInterface::class);

    $manifest = ['assets' => [[
      'file_uuid' => 'deadbeef-dead-beef-dead-beefdeadbeef',
      'sha256' => str_repeat('a', 64),
      'size' => 4,
      'mime' => 'text/plain',
      'filename' => 'evil.txt',
      'uri' => 'temporary://cg-evil.txt',
    ]]];

    $result = $applier->apply(
      'deadbeef-dead-beef-dead-beefdeadbeef',
      $manifest,
      $reader,
    );
    $this->assertFalse($result->success);
    $this->assertStringContainsString('only public:// / private://', (string) $result->errorMessage);
  }

  /**
   * Identical bytes already on disk are not re-written (dedup).
   */
  public function testRepeatedApplyDoesNotRewriteIdenticalBytes(): void {
    $author = User::create(['name' => 'dedup author', 'status' => 1]);
    $author->save();

    $fileSystem = $this->container->get('file_system');
    $stableName = 'dedup-' . bin2hex(random_bytes(4)) . '.txt';
    $sourceUri = 'private://' . $stableName;
    $bytes = 'identical bytes for the dedup check';
    file_put_contents($sourceUri, $bytes);
    $sourcePath = $fileSystem->realpath($sourceUri);

    $file = File::create([
      'uri' => $sourceUri,
      'filename' => $stableName,
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();
    $fileUuid = (string) $file->uuid();
    $this->container->get('content_graph.live_indexer')->indexDependencyClosure($file);

    $output = tempnam(sys_get_temp_dir(), 'cg-dedup-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

    try {
      $this->container->get(ContentPackageBuilderInterface::class)->build(
        roots: [['entity_type' => 'file', 'uuid' => $fileUuid]],
        outputPath: $output,
        options: ['include_private' => TRUE],
      );

      // First apply — should land bytes (target already has them, dedup
      // path triggers and is a no-op write).
      $mtimeBefore = filemtime($sourcePath);
      clearstatcache(TRUE, $sourcePath);
      sleep(1);

      $report = $this->container->get(ImportApplierInterface::class)->apply($output);
      $this->assertTrue($report->completed);

      clearstatcache(TRUE, $sourcePath);
      $mtimeAfter = filemtime($sourcePath);

      $this->assertSame($mtimeBefore, $mtimeAfter, 'Dedup must skip the write when bytes already match.');
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
      $reappliedPath = $fileSystem->realpath($sourceUri);
      if ($reappliedPath && file_exists($reappliedPath)) {
        @unlink($reappliedPath);
      }
    }
  }

}
