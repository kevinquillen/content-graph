<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\Asset;
use Drupal\content_graph\Package\PackageWriterInterface;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the ZIP-based package writer.
 *
 * @group content_graph
 */
final class ZipPackageWriterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * The writer must emit a valid zip whose checksums.json covers every file.
   */
  public function testWritesArchiveWithCoveringChecksums(): void {
    $writer = $this->container->get(PackageWriterInterface::class);
    $output = tempnam(sys_get_temp_dir(), 'cg-package-') . '.zip';
    if (file_exists($output)) {
      unlink($output);
    }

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
      $writer->write(
        outputPath: $output,
        manifest: ['schema' => 'manifest-schema'],
        graph: ['roots' => [['entity_type' => 'node', 'uuid' => 'abc']]],
        entities: ['entities/node/abc.json' => ['uuid' => 'abc']],
        assets: [$asset],
      );

      $this->assertFileExists($output);

      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($output) === TRUE);

      $names = [];
      for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
      }
      $this->assertContains('manifest.json', $names);
      $this->assertContains('graph.json', $names);
      $this->assertContains('entities/node/abc.json', $names);
      $this->assertContains('assets/sha256/' . $assetHash, $names);
      $this->assertContains('checksums.json', $names);

      $checksums = json_decode($zip->getFromName('checksums.json'), TRUE);
      $this->assertSame('sha256', $checksums['algorithm']);
      $this->assertArrayHasKey('manifest.json', $checksums['files']);
      $this->assertArrayHasKey('graph.json', $checksums['files']);
      $this->assertArrayHasKey('entities/node/abc.json', $checksums['files']);
      $this->assertSame($assetHash, $checksums['files']['assets/sha256/' . $assetHash]);
      $zip->close();

      // No half-written tmp file should survive.
      $partials = glob($output . '.partial-*') ?: [];
      $this->assertSame([], $partials);
    } finally {
      if (file_exists($output)) {
        unlink($output);
      }
      if (file_exists($assetTmp)) {
        unlink($assetTmp);
      }
    }
  }

}
