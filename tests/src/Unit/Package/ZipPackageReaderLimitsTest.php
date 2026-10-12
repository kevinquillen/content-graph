<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Package;

use Drupal\content_graph\Package\PackageEntryTooLargeException;
use Drupal\content_graph\Package\ZipPackageReader;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the reader caps what it inflates into memory.
 *
 * The reader's open() decodes the control files before PackageValidator
 * runs any of its zip-bomb checks, and the validator's own entity pass
 * decodes every entity payload, so the validator's caps arrived too late
 * to protect either read. The memory assertions are the point: refusing
 * the entry is not enough if the reader inflated it first and refused
 * afterwards.
 */
#[Group('content_graph')]
final class ZipPackageReaderLimitsTest extends UnitTestCase {

  /**
   * Cap used by these tests, small enough to build fixtures quickly.
   */
  private const LIMIT = 64 * 1024;

  /**
   * Size of an oversized entry: far over the cap, a few KiB compressed.
   */
  private const OVERSIZED = 8 * 1024 * 1024;

  /**
   * Archives created by a test, removed afterwards.
   *
   * @var list<string>
   */
  private array $paths = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->paths as $path) {
      @unlink($path);
    }
    parent::tearDown();
  }

  /**
   * An oversized control file is refused without being inflated.
   */
  #[DataProvider('controlFileNames')]
  public function testOversizedControlFileIsRefusedBeforeDecompressing(string $name): void {
    $path = $this->archive([$name => $this->paddedJson(self::OVERSIZED)] + $this->controlFiles());
    $reader = new ZipPackageReader(maxControlFileBytes: self::LIMIT);

    memory_reset_peak_usage();
    $baseline = memory_get_usage();
    try {
      $reader->open($path);
      $this->fail(sprintf('An oversized %s was accepted.', $name));
    }
    catch (PackageEntryTooLargeException $e) {
      $this->assertStringContainsString($name, $e->getMessage());
      $this->assertStringContainsString('refused before decompressing', $e->getMessage());
    }

    $this->assertLessThan(
      self::OVERSIZED / 4,
      memory_get_peak_usage() - $baseline,
      'The reader must refuse from the central directory, not after inflating the entry.',
    );
  }

  /**
   * Provides each control file the reader decodes on open().
   */
  public static function controlFileNames(): array {
    return [
      'manifest' => ['manifest.json'],
      'graph' => ['graph.json'],
      'checksums' => ['checksums.json'],
      'optional assets manifest' => ['assets.json'],
    ];
  }

  /**
   * An oversized entity payload is refused when iteration reaches it.
   *
   * Entities sort by path, so the small one is yielded first: refusing
   * one payload must not have stopped the reader from serving the others.
   */
  public function testOversizedEntityPayloadIsRefused(): void {
    $path = $this->archive($this->controlFiles() + [
      'entities/node/a-small.json' => '{"entity_type":"node","uuid":"a-small","bundle":"page"}',
      'entities/node/b-large.json' => $this->paddedJson(self::OVERSIZED),
    ]);
    $reader = new ZipPackageReader(maxEntityFileBytes: self::LIMIT);
    $reader->open($path);

    $entities = $reader->iterateEntities();
    $this->assertSame('a-small', $entities->current()['payload']['uuid']);

    memory_reset_peak_usage();
    $baseline = memory_get_usage();
    try {
      $entities->next();
      $this->fail('An oversized entity payload was accepted.');
    }
    catch (PackageEntryTooLargeException $e) {
      $this->assertStringContainsString('entities/node/b-large.json', $e->getMessage());
    }
    finally {
      $reader->close();
    }

    $this->assertLessThan(self::OVERSIZED / 4, memory_get_peak_usage() - $baseline);
  }

  /**
   * An entry exactly at a cap is read, so the cap is not off by one.
   */
  public function testEntryAtTheCapIsRead(): void {
    $atLimit = $this->paddedJson(self::LIMIT);
    $this->assertSame(self::LIMIT, strlen($atLimit));

    $path = $this->archive(['manifest.json' => $atLimit] + $this->controlFiles() + ['entities/node/n.json' => $atLimit]);
    $reader = new ZipPackageReader(maxControlFileBytes: self::LIMIT, maxEntityFileBytes: self::LIMIT);
    $reader->open($path);

    try {
      $this->assertArrayHasKey('pad', $reader->getManifest());
      $this->assertCount(1, iterator_to_array($reader->iterateEntities()));
    }
    finally {
      $reader->close();
    }
  }

  /**
   * An archive that understates a size is refused on the bytes it inflates.
   *
   * The declared size passes the up-front check here, so only the counted
   * read stands between the entry and memory. It stops one byte past the
   * cap, so the refusal costs the cap, not the entry's real size.
   */
  public function testUnderstatedSizeIsRefusedByTheCountedRead(): void {
    $real = $this->paddedJson(self::OVERSIZED);
    $path = $this->archive(['manifest.json' => $real] + $this->controlFiles());
    $this->falsifyDeclaredSize($path, strlen($real), 100);
    $reader = new ZipPackageReader(maxControlFileBytes: self::LIMIT);

    memory_reset_peak_usage();
    $baseline = memory_get_usage();
    try {
      $reader->open($path);
      $this->fail('An entry understating its size was read in full.');
    }
    catch (PackageEntryTooLargeException $e) {
      $this->assertStringContainsString('inflates past', $e->getMessage());
    }

    $this->assertLessThan(self::OVERSIZED / 4, memory_get_peak_usage() - $baseline);
  }

  /**
   * Configured caps are used, and an unset or zero one falls back.
   */
  public function testCapsComeFromConfigWithDefaults(): void {
    $path = $this->archive(['manifest.json' => $this->paddedJson(2 * self::LIMIT)] + $this->controlFiles());

    $configured = ZipPackageReader::fromConfig($this->getConfigFactoryStub([
      'content_graph.async' => ['package_max_control_file_bytes' => self::LIMIT],
    ]));
    try {
      $configured->open($path);
      $this->fail('The configured cap was ignored.');
    }
    catch (PackageEntryTooLargeException $e) {
      $this->assertStringContainsString('manifest.json declares', $e->getMessage());
    }

    $defaulted = ZipPackageReader::fromConfig($this->getConfigFactoryStub([
      'content_graph.async' => ['package_max_control_file_bytes' => 0],
    ]));
    $defaulted->open($path);
    $this->assertArrayHasKey('pad', $defaulted->getManifest(), 'A zero cap must mean the default, not refuse everything.');
    $defaulted->close();
  }

  /**
   * Returns minimal valid control files.
   */
  private function controlFiles(): array {
    return [
      'manifest.json' => '{"package_uuid":"p","counts":{}}',
      'graph.json' => '{"roots":[]}',
      'checksums.json' => '{"algorithm":"sha256","files":{}}',
    ];
  }

  /**
   * Builds a JSON object of exactly $bytes bytes that compresses to little.
   */
  private function paddedJson(int $bytes): string {
    return '{"pad":"' . str_repeat('a', $bytes - 10) . '"}';
  }

  /**
   * Writes the entries to a new archive and returns its path.
   */
  private function archive(array $entries): string {
    $path = tempnam(sys_get_temp_dir(), 'cg-limits-') . '.zip';
    $this->paths[] = $path;

    $zip = new \ZipArchive();
    $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    foreach ($entries as $name => $contents) {
      $zip->addFromString($name, $contents);
    }
    $zip->close();

    return $path;
  }

  /**
   * Rewrites an entry's declared uncompressed size in both ZIP headers.
   *
   * The size is a little-endian 32-bit field in the local file header and
   * again in the central directory. The fixture's real size is distinctive
   * enough that its byte pattern occurs only in those two places, which
   * the assertion confirms before anything is changed.
   */
  private function falsifyDeclaredSize(string $path, int $real, int $claimed): void {
    $bytes = (string) file_get_contents($path);
    $this->assertSame(2, substr_count($bytes, pack('V', $real)), 'Precondition: the size appears once per header.');

    file_put_contents($path, str_replace(pack('V', $real), pack('V', $claimed), $bytes));
  }

}
