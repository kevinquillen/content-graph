<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers StagingDispatcher end-to-end against a stub remote client.
 *
 * Both code paths matter — push-succeeds writes a 'sent' row to the
 * log; transport error writes a 'failed' row with the error message.
 * Configuration errors (missing destination, missing key) throw
 * rather than logging, so we cover those too.
 */
#[Group('content_graph_staging')]
final class StagingDispatcherTest extends KernelTestBase {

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

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // private:// is mandatory for the dispatcher; wire it up before
    // setUp() asks for any container services that touch the
    // filesystem.
    $privateDir = $this->siteDirectory . '/private';
    if (!is_dir($privateDir)) {
      mkdir($privateDir, 0775, TRUE);
    }
    $this->setSetting('file_private_path', $privateDir);
  }

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installConfig(['key']);
    $this->installEntitySchema('user');


    // Create a Key entity holding the password.
    Key::create([
      'id' => 'stg_pwd',
      'label' => 'Staging password',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'secret-pw'],
    ])->save();

    // Create a destination pointing nowhere — the stub client decides
    // success/failure, the URL is not actually fetched.
    StagingDestination::create([
      'id' => 'staging_a',
      'label' => 'Staging A',
      'base_url' => 'https://staging.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'timeout_seconds' => 30,
    ])->save();

    // Swap in stub remote client + stub builder. The dispatcher's
    // service-def references the underlying ids ('content_graph.package.builder',
    // 'content_graph.import.async.remote_client'), so we set both
    // those AND the interface aliases for safety.
    $stubClient = new StubAsyncRemoteImportClient();
    $stubBuilder = new StubPackageBuilder();
    $this->container->set('content_graph.import.async.remote_client', $stubClient);
    $this->container->set(AsyncRemoteImportClientInterface::class, $stubClient);
    $this->container->set('content_graph.package.builder', $stubBuilder);
    $this->container->set(ContentPackageBuilderInterface::class, $stubBuilder);
  }

  public function testSuccessfulDispatchWritesSentLogRow(): void {
    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-aaa',
      'status_token' => 'tok-aaa',
      'status_url' => 'https://staging.example.com/content-graph/import-job/job-aaa',
    ]);

    $dispatcher = $this->container->get(StagingDispatcherInterface::class);
    $result = $dispatcher->dispatch(
      [['entity_type' => 'node', 'uuid' => 'node-uuid-1']],
      'staging_a',
      'first push',
    );

    $this->assertTrue($result->isSuccess());
    $this->assertSame('job-aaa', $result->remoteJobUuid);
    $this->assertSame('tok-aaa', $result->statusToken);
    $this->assertSame('pkg-uuid-stub', $result->packageUuid);

    $rows = $this->dispatchLog()->recent(5);
    $this->assertCount(1, $rows);
    $this->assertSame('sent', $rows[0]['status']);
    $this->assertSame('staging_a', $rows[0]['destination_id']);
    $this->assertSame('job-aaa', $rows[0]['remote_job_uuid']);
    $this->assertSame('tok-aaa', $rows[0]['status_token']);
    $this->assertSame(1, (int) $rows[0]['root_count']);
    $this->assertSame('first push', $rows[0]['note']);
    $this->assertNotEmpty($rows[0]['roots_json']);
    $decodedRoots = json_decode((string) $rows[0]['roots_json'], TRUE);
    $this->assertSame([['entity_type' => 'node', 'uuid' => 'node-uuid-1']], $decodedRoots);
  }

  public function testTransportFailureWritesFailedLogRow(): void {
    $this->stubRemoteClient()->setNextException(new \RuntimeException('connection refused'));

    $dispatcher = $this->container->get(StagingDispatcherInterface::class);
    $result = $dispatcher->dispatch(
      [['entity_type' => 'node', 'uuid' => 'node-uuid-1']],
      'staging_a',
      NULL,
    );

    $this->assertFalse($result->isSuccess());
    $this->assertNull($result->remoteJobUuid);
    $this->assertStringContainsString('connection refused', $result->error ?? '');

    $rows = $this->dispatchLog()->recent(5);
    $this->assertCount(1, $rows);
    $this->assertSame('failed', $rows[0]['status']);
    $this->assertStringContainsString('connection refused', (string) $rows[0]['error']);
  }

  public function testMissingDestinationThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('StagingDestination "ghost"');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => 'x']],
      'ghost',
    );
  }

  public function testMissingKeyThrows(): void {
    StagingDestination::create([
      'id' => 'staging_b',
      'label' => 'Staging B',
      'base_url' => 'https://b.example.com',
      'auth_username' => 'editor',
      'key_id' => 'ghost_key',
    ])->save();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Key "ghost_key" resolved to empty value');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => 'x']],
      'staging_b',
    );
  }

  private function dispatchLog(): DispatchLogInterface {
    return $this->container->get(DispatchLogInterface::class);
  }

  private function stubRemoteClient(): StubAsyncRemoteImportClient {
    /** @var StubAsyncRemoteImportClient $stub */
    $stub = $this->container->get(AsyncRemoteImportClientInterface::class);
    return $stub;
  }

  private function makeStubRemoteClient(): AsyncRemoteImportClientInterface {
    return new StubAsyncRemoteImportClient();
  }

  private function makeStubBuilder(): ContentPackageBuilderInterface {
    return new StubPackageBuilder();
  }

}
