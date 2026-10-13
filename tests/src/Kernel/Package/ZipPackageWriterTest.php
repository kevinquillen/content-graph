<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\Asset;
use Drupal\content_graph\Package\PackageWriterInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the streaming ZIP-based package writer.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ZipPackageWriterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * Happy-path streaming write produces a valid archive with full checksums.
   */
  public function testStreamingWriteProducesArchive(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = $this->tempZipPath();

    $assetTmp = tempnam(sys_get_temp_dir(), 'cg-asset-');
    $assetBytes = 'binary asset bytes';
    file_put_contents($assetTmp, $assetBytes);
    $assetHash = hash('sha256', $assetBytes);
    $asset = new Asset(
      fileUuid: 'file-uuid-1',
      sha256: $assetHash,
      size: strlen($assetBytes),
      mime: 'text/plain',
      filename: 'asset.txt',
      uri: 'public://asset.txt',
      realPath: $assetTmp,
    );

    try {
      $writer->open($output);
      $writer->writeGraph(['roots' => [['entity_type' => 'node', 'uuid' => 'abc']]]);
      $writer->writeEntity('entities/node/abc.json', ['uuid' => 'abc']);
      $writer->writeAsset($asset);
      $writer->writeManifest(['schema' => 'manifest-schema']);
      $writer->close();

      $this->assertFileExists($output);
      $names = $this->archiveNames($output);
      $this->assertContains('manifest.json', $names);
      $this->assertContains('graph.json', $names);
      $this->assertContains('entities/node/abc.json', $names);
      $this->assertContains('assets/sha256/' . $assetHash, $names);
      $this->assertContains('checksums.json', $names);

      $checksums = $this->readArchiveJson($output, 'checksums.json');
      $this->assertSame('sha256', $checksums['algorithm']);
      $this->assertSame($assetHash, $checksums['files']['assets/sha256/' . $assetHash]);
      $this->assertArrayHasKey('manifest.json', $checksums['files']);
      $this->assertArrayHasKey('graph.json', $checksums['files']);
      $this->assertArrayHasKey('entities/node/abc.json', $checksums['files']);

      $this->assertSame([], $this->partialFiles($output));
    } finally {
      $this->cleanup([$output, $assetTmp]);
    }
  }

  /**
   * Asset bytes with the same SHA-256 dedupe inside a single package.
   */
  public function testIdenticalAssetsAreDedupedInsidePackage(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = $this->tempZipPath();

    $tmp = tempnam(sys_get_temp_dir(), 'cg-dupe-');
    file_put_contents($tmp, 'dupe bytes');
    $hash = hash('sha256', 'dupe bytes');
    $assetA = new Asset('a', $hash, 10, 'text/plain', 'a.txt', 'public://a.txt', $tmp);
    $assetB = new Asset('b', $hash, 10, 'text/plain', 'b.txt', 'public://b.txt', $tmp);

    try {
      $writer->open($output);
      $writer->writeGraph(['roots' => []]);
      $writer->writeAsset($assetA);
      $writer->writeAsset($assetB);
      $writer->writeManifest(['schema' => 'm']);
      $writer->close();

      $names = $this->archiveNames($output);
      $matches = array_filter($names, static fn (string $n): bool => str_starts_with($n, 'assets/sha256/'));
      $this->assertCount(1, $matches, 'Identical bytes must appear once in the archive.');
    } finally {
      $this->cleanup([$output, $tmp]);
    }
  }

  /**
   * Abort() removes the partial file and leaves the destination clean.
   */
  public function testAbortRemovesPartialFile(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = $this->tempZipPath();

    $writer->open($output);
    $writer->writeGraph(['roots' => []]);
    $writer->writeEntity('entities/node/abc.json', ['uuid' => 'abc']);
    $writer->abort();

    $this->assertFileDoesNotExist($output, 'Destination must not exist after abort.');
    $this->assertSame([], $this->partialFiles($output), 'Partial file must be removed by abort.');
  }

  /**
   * A zip that fails to finalize reports why, and the writer recovers.
   *
   * ZipArchive reads added files only when the archive is closed, so an
   * asset removed in between makes close() fail. The archive is unusable
   * after that, and the cleanup used to close it a second time, which
   * threw "Invalid or uninitialized Zip object" in place of the real
   * error and left the writer stuck open for the next package.
   */
  public function testFailedFinalizeReportsTheRealError(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = $this->tempZipPath();
    $assetTmp = tempnam(sys_get_temp_dir(), 'cg-vanishing-');
    file_put_contents($assetTmp, 'gone before close');

    $writer->open($output);
    $writer->writeGraph(['roots' => []]);
    $writer->writeAsset(new Asset(
      fileUuid: 'file-uuid-1',
      sha256: hash('sha256', 'gone before close'),
      size: 17,
      mime: 'text/plain',
      filename: 'vanishing.txt',
      uri: 'public://vanishing.txt',
      realPath: $assetTmp,
    ));
    $writer->writeManifest(['schema' => 'manifest-schema']);
    unlink($assetTmp);

    try {
      $writer->close();
      $this->fail('A package with a missing asset was finalized.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('Failed to finalize zip', $e->getMessage());
      $this->assertStringContainsString('No such file', $e->getMessage(), 'The cause from libzip is kept.');
    }

    $this->assertFileDoesNotExist($output);
    $this->assertSame([], $this->partialFiles($output), 'Partial file must be removed.');

    $writer->open($output);
    $writer->abort();
  }

  /**
   * Closing without graph.json or manifest.json must fail loudly.
   */
  public function testCloseRequiresGraphAndManifest(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = $this->tempZipPath();

    try {
      $writer->open($output);
      $this->expectException(\LogicException::class);
      $writer->close();
    } finally {
      $writer->abort();
      $this->cleanup([$output]);
    }
  }

  /**
   * Returns a unique temporary path for a package archive.
   */
  private function tempZipPath(): string {
    $path = tempnam(sys_get_temp_dir(), 'cg-pkg-') . '.zip';
    if (file_exists($path)) {
      unlink($path);
    }
    return $path;
  }

  /**
   * Lists the entry names contained in the archive.
   *
   * @return list<string>
   *   The file names inside the archive.
   */
  private function archiveNames(string $path): array {
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path) === TRUE);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $names[] = $zip->getNameIndex($i);
    }
    $zip->close();
    return $names;
  }

  /**
   * Reads and decodes a JSON entry from the archive.
   */
  private function readArchiveJson(string $path, string $name): array {
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path) === TRUE);
    $contents = $zip->getFromName($name);
    $zip->close();
    return json_decode($contents, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Lists the partial files left beside the given output path.
   *
   * @return list<string>
   *   The partial file paths matching the output prefix.
   */
  private function partialFiles(string $output): array {
    return glob($output . '.partial-*') ?: [];
  }

  /**
   * Removes the given files if they still exist.
   */
  private function cleanup(array $paths): void {
    foreach ($paths as $path) {
      if (is_string($path) && file_exists($path)) {
        @unlink($path);
      }
    }
  }

}
