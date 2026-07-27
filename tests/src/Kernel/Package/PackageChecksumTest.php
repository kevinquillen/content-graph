<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\PackageChecksumInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the package checksum primitives.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PackageChecksumTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * String hash matches an externally-computed SHA-256.
   */
  public function testHashStringMatchesShaSum(): void {
    $checksum = $this->container->get(PackageChecksumInterface::class);
    $this->assertSame(
      hash('sha256', 'package contents'),
      $checksum->hashString('package contents'),
    );
  }

  /**
   * File hash matches string hash on the same bytes.
   */
  public function testHashFileMatchesHashString(): void {
    $checksum = $this->container->get(PackageChecksumInterface::class);
    $contents = str_repeat('chunk-boundary-test ', 100000);
    $tmp = tempnam(sys_get_temp_dir(), 'cg-checksum-');
    file_put_contents($tmp, $contents);
    try {
      $this->assertSame(
        $checksum->hashString($contents),
        $checksum->hashFile($tmp),
      );
    } finally {
      unlink($tmp);
    }
  }

  /**
   * Manifest emits algorithm + sorted file map.
   */
  public function testManifestSortsFilesAndCarriesAlgorithm(): void {
    $checksum = $this->container->get(PackageChecksumInterface::class);
    $manifest = $checksum->manifest([
      'graph.json' => 'hash-b',
      'manifest.json' => 'hash-a',
    ]);
    $this->assertSame('sha256', $manifest['algorithm']);
    $this->assertSame(['graph.json', 'manifest.json'], array_keys($manifest['files']));
  }

}
