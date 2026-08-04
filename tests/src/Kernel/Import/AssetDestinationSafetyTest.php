<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Import;

use Drupal\content_graph\Import\AssetApplierInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a package cannot choose where its bytes land.
 *
 * The uri in assets.json arrives inside a package, which on the remote
 * import path is posted over HTTP by another site, so it is untrusted
 * input. Two holes let it name any writable location on disk: a uri with
 * no stream scheme was "accepted as-is", and the real-path resolver fell
 * back to using the uri verbatim whenever the stream wrapper declined to
 * resolve it, which is exactly when a local stream has refused the path
 * for landing outside its own directory.
 *
 * Together those meant a package could name /var/www/html/docroot/index.php
 * and have its own bytes written there by anyone holding the import
 * permission. That is privilege escalation from "may promote content" to
 * arbitrary file write.
 *
 * Enforcement is deliberately delegated: requiring a scheme hands
 * containment to core's LocalStream, which resolves and then refuses
 * anything outside the wrapper directory. This does not reimplement that.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class AssetDestinationSafetyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'file', 'system', 'user'];

  /**
   * The applier under test.
   */
  private AssetApplierInterface $applier;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(['system']);
    $this->applier = $this->container->get(AssetApplierInterface::class);
  }

  /**
   * An absolute path with no stream scheme is refused.
   */
  public function testSchemelessAbsolutePathIsRefused(): void {
    $result = $this->applyTo('/tmp/content-graph-should-not-exist.txt');

    $this->assertFalse($result->success);
    $this->assertStringContainsString('valid stream scheme is required', (string) $result->errorMessage);
    $this->assertFileDoesNotExist('/tmp/content-graph-should-not-exist.txt');
  }

  /**
   * A uri escaping its stream wrapper's directory is refused.
   *
   * Checked here rather than left to the wrapper. Core's LocalStream does
   * refuse a path resolving outside its directory, but that depends on
   * realpath() semantics which the kernel test environment's virtual
   * filesystem does not reproduce: under vfsStream realpath() returns
   * `.../files/../../escaped.txt` unnormalized, so the protection this
   * would have relied on is invisible to any test. For an untrusted
   * destination that is not a good enough basis.
   */
  public function testTraversalOutsideTheWrapperIsRefused(): void {
    $result = $this->applyTo('public://../../escaped.txt');

    $this->assertFalse($result->success);
    $this->assertStringContainsString('valid stream scheme is required', (string) $result->errorMessage);
  }

  /**
   * A scheme the site does not provide is refused.
   */
  public function testUnknownSchemeIsRefused(): void {
    $result = $this->applyTo('evil://somewhere/payload.txt');

    $this->assertFalse($result->success);
    $this->assertStringContainsString('valid stream scheme is required', (string) $result->errorMessage);
  }

  /**
   * An ordinary destination inside the wrapper still works.
   *
   * Without this the refusals above could be passing because the applier
   * refuses everything.
   */
  public function testOrdinaryDestinationInsideTheWrapperIsAccepted(): void {
    $result = $this->applyTo('public://cg-test/ok.txt');

    $this->assertTrue($result->success, (string) $result->errorMessage);
    $this->assertTrue($result->bytesWritten);
    $this->assertSame('hello', file_get_contents('public://cg-test/ok.txt'));
  }

  /**
   * Replacing an existing file preserves the bytes it displaced.
   *
   * Rollback used to unlink the newly written file and stop, which left
   * nothing where a file had been: strictly worse than the state the
   * import began in. The displaced bytes are now set aside so the
   * orchestrator can put them back.
   */
  public function testReplacingFilePreservesDisplacedBytes(): void {
    $dir = 'public://cg-test';
    $this->container->get('file_system')
      ->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($dir . '/ok.txt', 'ORIGINAL');

    $result = $this->applyTo('public://cg-test/ok.txt');

    $this->assertTrue($result->success, (string) $result->errorMessage);
    $this->assertSame('hello', file_get_contents('public://cg-test/ok.txt'), 'The new bytes landed.');
    $this->assertNotNull($result->replacedBackupPath, 'The displaced bytes must be recoverable.');
    $this->assertSame(
      'ORIGINAL',
      file_get_contents($result->replacedBackupPath),
      'The backup must hold what was there before.',
    );
  }

  /**
   * Writing where nothing existed reports no backup.
   *
   * Otherwise rollback would try to restore a file that never existed.
   */
  public function testWritingToFreshPathReportsNoBackup(): void {
    $result = $this->applyTo('public://cg-test/brand-new.txt');

    $this->assertTrue($result->success, (string) $result->errorMessage);
    $this->assertNull($result->replacedBackupPath);
  }

  /**
   * Helper: applies a one-asset manifest naming the given destination.
   */
  private function applyTo(string $uri): object {
    $bytes = 'hello';
    $manifest = [
      'assets' => [[
        'file_uuid' => 'aaaaaaaa-1111-4222-8333-444444444444',
        'uri' => $uri,
        'sha256' => hash('sha256', $bytes),
      ],
      ],
    ];
    return $this->applier->apply(
      'aaaaaaaa-1111-4222-8333-444444444444',
      $manifest,
      $this->readerYielding($bytes),
    );
  }

  /**
   * Helper: a reader that writes fixed bytes wherever it is told.
   *
   * Stands in for the package archive so the test exercises destination
   * handling rather than zip extraction.
   */
  private function readerYielding(string $bytes): PackageReaderInterface {
    $reader = $this->createMock(PackageReaderInterface::class);
    $reader->method('extractAssetTo')->willReturnCallback(
      static fn (string $packagePath, string $destination): bool =>
        file_put_contents($destination, $bytes) !== FALSE,
    );
    return $reader;
  }

}
