<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph_staging\Dispatch\StagingDispatcher;
use Drupal\content_graph_staging\Dispatch\StagingRetentionService;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers StagingRetentionService — the cron sweep for stranded
 * outbound packages.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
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

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installConfig(['content_graph_staging']);
  }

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
   * Old dispatch log rows are purged; recent rows survive.
   */
  public function testDispatchLogPurgesOldRows(): void {
    $db = $this->container->get('database');
    $now = $this->container->get('datetime.time')->getCurrentTime();

    // Insert one very-old row and one fresh row.
    $oldId = $db->insert('content_graph_staging_dispatch')->fields([
      'dispatched_at' => $now - (7776000 + 86400), // 91 days
      'dispatched_by_uid' => 1,
      'destination_id' => 'staging_a',
      'package_uuid' => 'old',
      'remote_job_uuid' => '',
      'status_token' => '',
      'status_url' => '',
      'status' => 'sent',
      'bytes_uploaded' => 1,
      'root_count' => 1,
      'roots_json' => '[]',
    ])->execute();
    $freshId = $db->insert('content_graph_staging_dispatch')->fields([
      'dispatched_at' => $now - 86400, // 1 day
      'dispatched_by_uid' => 1,
      'destination_id' => 'staging_a',
      'package_uuid' => 'fresh',
      'remote_job_uuid' => '',
      'status_token' => '',
      'status_url' => '',
      'status' => 'sent',
      'bytes_uploaded' => 1,
      'root_count' => 1,
      'roots_json' => '[]',
    ])->execute();

    $purged = $this->container->get('content_graph_staging.retention')
      ->purgeDispatchLog();
    $this->assertSame(1, $purged);

    $remaining = $db->select('content_graph_staging_dispatch', 'd')
      ->fields('d', ['id'])
      ->execute()
      ->fetchCol();
    $this->assertEqualsCanonicalizing([(string) $freshId], array_map('strval', $remaining));
  }

  /**
   * Retention 0 disables purge entirely.
   */
  public function testDispatchLogRetentionDisabledSkipsPurge(): void {
    $this->config('content_graph_staging.settings')
      ->set('dispatch_log_retention_seconds', 0)
      ->save();
    $db = $this->container->get('database');
    $db->insert('content_graph_staging_dispatch')->fields([
      'dispatched_at' => 1, // very old
      'dispatched_by_uid' => 1,
      'destination_id' => 'staging_a',
      'package_uuid' => 'ancient',
      'remote_job_uuid' => '',
      'status_token' => '',
      'status_url' => '',
      'status' => 'sent',
      'bytes_uploaded' => 1,
      'root_count' => 1,
      'roots_json' => '[]',
    ])->execute();

    $purged = $this->container->get('content_graph_staging.retention')
      ->purgeDispatchLog();
    $this->assertSame(0, $purged);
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
