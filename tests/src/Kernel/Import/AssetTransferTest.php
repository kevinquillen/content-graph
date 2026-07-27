<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * End-to-end test: package a File entity with bytes, wipe, apply, verify.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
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

    // Use the temporary:// stream wrapper for the File entity's URI —
    // this matches real Drupal usage (File entities always carry a
    // stream-wrapper URI, never an absolute path) and lets the
    // PackageValidator's URI safety check pass without relaxing it.
    $fileSystem = $this->container->get('file_system');
    $stableName = 'imported-' . bin2hex(random_bytes(4)) . '.txt';
    $sourceUri = 'temporary://' . $stableName;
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
   * Identical bytes already on disk are not re-written (dedup).
   */
  public function testRepeatedApplyDoesNotRewriteIdenticalBytes(): void {
    $author = User::create(['name' => 'dedup author', 'status' => 1]);
    $author->save();

    $fileSystem = $this->container->get('file_system');
    $stableName = 'dedup-' . bin2hex(random_bytes(4)) . '.txt';
    $sourceUri = 'temporary://' . $stableName;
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
