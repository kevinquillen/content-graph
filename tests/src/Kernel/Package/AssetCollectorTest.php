<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Package;

use Drupal\content_graph\Package\AssetCollectorInterface;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the asset collector that produces content-addressed Asset records.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class AssetCollectorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'file',
    'system',
    'user',
  ];

  /**
   * The asset collector under test.
   */
  private AssetCollectorInterface $collector;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->collector = $this->container->get(AssetCollectorInterface::class);
  }

  /**
   * Public-scheme files are hashed and collected.
   */
  public function testCollectsPublicSchemeFile(): void {
    $author = User::create(['name' => 'asset author', 'status' => 1]);
    $author->save();

    $contents = 'package asset payload';
    $expected_hash = hash('sha256', $contents);
    file_put_contents('public://collector-test.txt', $contents);

    $file = File::create([
      'uri' => 'public://collector-test.txt',
      'filename' => 'collector-test.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();

    $result = $this->collector->collect([$file]);
    $this->assertCount(1, $result['assets']);
    $this->assertSame([], $result['warnings']);

    $asset = $result['assets'][0];
    $this->assertSame($expected_hash, $asset->sha256);
    $this->assertSame(strlen($contents), $asset->size);
    $this->assertSame('collector-test.txt', $asset->filename);
    $this->assertSame('assets/sha256/' . $expected_hash, $asset->packagePath());
  }

  /**
   * Private-scheme files are skipped with a warning unless opted in.
   *
   * The scheme check happens before any filesystem access, so this test does
   * not need the private:// wrapper to actually be registered — it only
   * needs a File entity whose URI claims the scheme. Verifying the opt-in
   * branch end-to-end requires a writable private wrapper and belongs in a
   * functional test.
   */
  public function testPrivateFilesSkippedByDefault(): void {
    $author = User::create(['name' => 'private author', 'status' => 1]);
    $author->save();

    $file = File::create([
      'uri' => 'private://secret.txt',
      'filename' => 'secret.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $file->save();

    $default = $this->collector->collect([$file]);
    $this->assertCount(0, $default['assets'], 'Private files must not appear in default collection.');
    $this->assertNotEmpty($default['warnings']);
    $this->assertStringContainsString('private://', $default['warnings'][0]);
    $this->assertStringContainsString('--include-private-files', $default['warnings'][0]);
  }

  /**
   * Identical bytes from different file entities dedupe to one asset record.
   */
  public function testIdenticalBytesAreDeduped(): void {
    $author = User::create(['name' => 'dedupe author', 'status' => 1]);
    $author->save();

    $contents = 'duplicate bytes';
    file_put_contents('public://dupe-a.txt', $contents);
    file_put_contents('public://dupe-b.txt', $contents);

    $a = File::create([
      'uri' => 'public://dupe-a.txt',
      'filename' => 'dupe-a.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $a->save();
    $b = File::create([
      'uri' => 'public://dupe-b.txt',
      'filename' => 'dupe-b.txt',
      'filemime' => 'text/plain',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $b->save();

    $result = $this->collector->collect([$a, $b]);
    $this->assertCount(1, $result['assets'], 'Same hash from two file entities must dedupe.');
  }

}
