<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph_staging\Dispatch\StagingDispatcher;
use Drupal\content_graph_staging\Dispatch\StagingRetentionService;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers StagingRetentionService — the cron sweep for stranded
 * outbound packages.
 */
#[Group('content_graph_staging')]
final class StagingRetentionServiceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'key',
    'content_graph',
    'content_graph_staging',
  ];

  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $privateDir = $this->siteDirectory . '/private';
    if (!is_dir($privateDir)) {
      mkdir($privateDir, 0775, TRUE);
    }
    $this->setSetting('file_private_path', $privateDir);
  }

  /**
   * Files older than the threshold are deleted; younger ones survive.
   */
  public function testStaleFilesAreDeleted(): void {
    $outboundDir = $this->reserveOutboundDir();

    $stalePath = $outboundDir . '/pkg_stale.zip';
    $freshPath = $outboundDir . '/pkg_fresh.zip';
    file_put_contents($stalePath, 'old');
    file_put_contents($freshPath, 'new');
    // Push the stale file's mtime well past the default threshold.
    touch($stalePath, time() - (StagingRetentionService::DEFAULT_STALE_SECONDS + 60));

    /** @var StagingRetentionService $retention */
    $retention = $this->container->get('content_graph_staging.retention');
    $stats = $retention->run();

    $this->assertSame(2, $stats['scanned']);
    $this->assertSame(1, $stats['deleted']);
    $this->assertSame(0, $stats['failed']);
    $this->assertFileDoesNotExist($stalePath);
    $this->assertFileExists($freshPath);
  }

  /**
   * Empty / missing outbound dir returns zeros instead of crashing.
   */
  public function testEmptyDirIsHarmless(): void {
    /** @var StagingRetentionService $retention */
    $retention = $this->container->get('content_graph_staging.retention');
    $this->assertSame(
      ['scanned' => 0, 'deleted' => 0, 'failed' => 0],
      $retention->run(),
    );
  }

  /**
   * Threshold is configurable per-call.
   */
  public function testCustomThresholdOverridesDefault(): void {
    $outboundDir = $this->reserveOutboundDir();
    $path = $outboundDir . '/pkg_just_old.zip';
    file_put_contents($path, 'x');
    touch($path, time() - 120);

    /** @var StagingRetentionService $retention */
    $retention = $this->container->get('content_graph_staging.retention');
    // Threshold 60s — the 120s-old file is stale by this rule.
    $stats = $retention->run(60);
    $this->assertSame(1, $stats['deleted']);
  }

  /**
   * Creates the outbound dir under the configured private:// and
   * returns its realpath.
   */
  private function reserveOutboundDir(): string {
    $fs = $this->container->get('file_system');
    $dirUri = StagingDispatcher::OUTBOUND_DIR_URI;
    $fs->prepareDirectory(
      $dirUri,
      \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY | \Drupal\Core\File\FileSystemInterface::MODIFY_PERMISSIONS,
    );
    return (string) $fs->realpath($dirUri);
  }

}
