<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use Drupal\node\Entity\NodeType;
use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers StagingDispatcher end-to-end against a stub remote client.
 *
 * Both code paths matter — push-succeeds writes a 'sent' row to the
 * log; transport error writes a 'failed' row with the error message.
 * Configuration errors (missing destination, missing key) throw
 * rather than logging, so we cover those too.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class StagingDispatcherTest extends KernelTestBase {

  /**
   * A builder error naming a server path and leaking credentials.
   */
  private const BUILD_FAILURE_DETAIL = 'Failed to finalize zip at /var/www/private/content_graph_staging/outbound/pkg_1.zip.partial-ab: '
    . 'fetch https://editor:hunter2@build.internal/zip';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'key',
    'trash',
    'views',
    'views_bulk_operations',
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * UUID of the published page node created in setUp().
   *
   * @var string
   */
  private string $nodeUuid;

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

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'trash']);
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('node_type');
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // Switch to user 1 so the access check passes; the dispatcher
    // invokes EntityInterface::access() against current_user.
    $admin = User::create([
      'name' => 'admin',
      'uid' => 1,
    ]);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);

    $node = Node::create([
      'type' => 'page',
      'title' => 'Hello',
    ]);
    $node->save();
    $this->nodeUuid = (string) $node->uuid();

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
    // service-def references the underlying service ids, so we set
    // both those AND the interface aliases for safety.
    $this->installStubs();
  }

  /**
   * Swaps in the stub remote client and package builder.
   *
   * Separate from setUp() because a container rebuild discards them, and
   * any test that changes trash.settings needs one.
   */
  private function installStubs(): void {
    $stubClient = new StubAsyncRemoteImportClient();
    $stubBuilder = new StubPackageBuilder();
    $this->container->set('content_graph.import.async.remote_client', $stubClient);
    $this->container->set(AsyncRemoteImportClientInterface::class, $stubClient);
    $this->container->set('content_graph.package.builder', $stubBuilder);
    $this->container->set(ContentPackageBuilderInterface::class, $stubBuilder);
  }

  /**
   * A trashed node dispatches, which is how a deletion is promoted.
   *
   * The root access check loads every declared root to verify the operator
   * may view it. An ordinary load cannot see a trashed entity, because
   * Trash's storage handler filters the column for the whole entity type —
   * so every deletion sent from the trash listing failed here with "Root
   * not found" for content the operator had just ticked.
   */
  public function testTrashedRootDispatches(): void {
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    // The rebuild drops the stubs installed in setUp().
    $this->installStubs();

    $node = Node::create(['type' => 'page', 'title' => 'to be deleted']);
    $node->save();
    $uuid = (string) $node->uuid();
    $node->delete();

    $this->assertSame(
      [],
      $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['uuid' => $uuid]),
      'Precondition: an ordinary load cannot see it, which is the whole trap.',
    );

    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-trash',
      'status_token' => 'tok-trash',
      'status_url' => 'https://staging.example.com/content-graph/import-job/job-trash',
    ]);

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $uuid]],
      'staging_a',
      'promoting a deletion',
    );

    $this->assertTrue($result->isSuccess(), $result->error ?? 'dispatch should succeed');
    $this->assertSame('job-trash', $result->remoteJobUuid);
  }

  /**
   * The push carries who built the package.
   *
   * The receiver reads operator_uuid from the request body, not from the
   * package manifest, so a client that omits it leaves every job row on
   * the remote with no operator at all. The failure is invisible from the
   * sending side, which is why it is asserted here.
   */
  public function testDispatchSendsTheOperatorUuid(): void {
    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-op',
      'status_token' => 'tok-op',
      'status_url' => 'https://staging.example.com/content-graph/import-job/job-op',
    ]);

    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
      NULL,
      'operator-uuid-under-test',
    );

    $this->assertSame(
      'operator-uuid-under-test',
      $this->stubRemoteClient()->lastOperatorUuid,
      'The operator has to reach the remote, or its job row has no author.',
    );
  }

  /**
   * A successful push writes a 'sent' row with the remote job details.
   */
  public function testSuccessfulDispatchWritesSentLogRow(): void {
    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-aaa',
      'status_token' => 'tok-aaa',
      'status_url' => 'https://staging.example.com/content-graph/import-job/job-aaa',
    ]);

    $dispatcher = $this->container->get(StagingDispatcherInterface::class);
    $result = $dispatcher->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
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
    $this->assertSame([['entity_type' => 'node', 'uuid' => $this->nodeUuid]], $decodedRoots);
  }

  /**
   * A transport failure writes a 'failed' row with the error message.
   */
  public function testTransportFailureWritesFailedLogRow(): void {
    $this->stubRemoteClient()->setNextException(new \RuntimeException('connection refused'));

    $dispatcher = $this->container->get(StagingDispatcherInterface::class);
    $result = $dispatcher->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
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

  /**
   * An unknown destination id throws before any push.
   */
  public function testMissingDestinationThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('StagingDestination "ghost"');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => 'x']],
      'ghost',
    );
  }

  /**
   * A destination whose key resolves to an empty value throws.
   */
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
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_b',
    );
  }

  /**
   * A root UUID with no matching entity throws.
   */
  public function testMissingRootEntityThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Root not found/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => '00000000-0000-0000-0000-000000000000']],
      'staging_a',
    );
  }

  /**
   * A user without view-access to a root is refused.
   */
  public function testAnonymousUserCannotDispatch(): void {
    // Switch to anonymous; node access denies view for unpublished
    // or non-public content. The page node we created is published,
    // so it would normally be viewable — to make the test deterministic
    // we explicitly use an unpublished node.
    $unpublished = Node::create([
      'type' => 'page',
      'title' => 'Draft',
      'status' => 0,
    ]);
    $unpublished->save();

    $anon = new AnonymousUserSession();
    $this->container->get('current_user')->setAccount($anon);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Access denied/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => (string) $unpublished->uuid()]],
      'staging_a',
    );
  }

  /**
   * Basic-auth credentials are scrubbed from the returned error.
   */
  public function testCredentialsAreScrubbedFromLoggedError(): void {
    $this->stubRemoteClient()->setNextException(new \RuntimeException(
      'cURL error 6: Could not resolve host. URL: https://editor:hunter2@staging.example.com/content-graph/import-async'
    ));

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );

    $this->assertFalse($result->isSuccess());
    $this->assertStringNotContainsString('hunter2', (string) $result->error);
    $this->assertStringContainsString('REDACTED', (string) $result->error);
  }

  /**
   * Returns the remote planner payload from preview() without logging.
   */
  public function testPreviewReturnsRemotePayloadWithoutLogging(): void {
    $previewPayload = [
      'package_uuid' => 'pkg-uuid-stub',
      'validation' => ['valid' => TRUE, 'errors' => [], 'warnings' => []],
      'preflight' => ['passed' => TRUE, 'findings' => []],
      'counts_by_status' => ['create' => 1],
      'can_apply' => TRUE,
      'items' => [
        ['entity_type' => 'node', 'uuid' => 'x', 'bundle' => 'page', 'status' => 'create', 'reason' => NULL],
      ],
    ];
    $this->stubRemoteClient()->setNextPreviewResponse($previewPayload);

    $result = $this->container->get(StagingDispatcherInterface::class)->preview(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );
    $this->assertSame('pkg-uuid-stub', $result['package_uuid']);
    $this->assertTrue($result['can_apply']);
    $this->assertSame(['create' => 1], $result['counts_by_status']);

    // No log row was written — preview must not touch the audit log.
    $rows = $this->dispatchLog()->recent(5);
    $this->assertCount(0, $rows);
  }

  /**
   * Enforces the same access checks on preview() as on dispatch().
   */
  public function testPreviewAppliesAccessAndProtectedChecks(): void {
    // Anonymous user, unpublished node — access check refuses
    // exactly like dispatch() does.
    $unpublished = Node::create([
      'type' => 'page',
      'title' => 'Draft',
      'status' => 0,
    ]);
    $unpublished->save();
    $anon = new AnonymousUserSession();
    $this->container->get('current_user')->setAccount($anon);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Access denied/');
    $this->container->get(StagingDispatcherInterface::class)->preview(
      [['entity_type' => 'node', 'uuid' => (string) $unpublished->uuid()]],
      'staging_a',
    );
  }

  /**
   * Builder-skipped roots surface as skippedCount on a success.
   */
  public function testSkippedCountIsSurfacedOnSuccess(): void {
    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-skip',
      'status_token' => 't',
      'status_url' => 'https://staging.example.com/x',
    ]);
    /** @var StubPackageBuilder $builder */
    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $builder->setNextSkipped([
      ['entity_type' => 'node', 'uuid' => 'a', 'reason' => 'missing_field'],
      ['entity_type' => 'node', 'uuid' => 'b', 'reason' => 'no_access'],
    ]);

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );
    $this->assertTrue($result->isSuccess());
    $this->assertSame(2, $result->skippedCount);
  }

  /**
   * A protected destination throws for a user lacking the permission.
   */
  public function testProtectedDestinationRequiresPermission(): void {
    StagingDestination::create([
      'id' => 'staging_prod',
      'label' => 'Production',
      'base_url' => 'https://prod.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'protected' => TRUE,
    ])->save();

    // The admin user we set up in setUp() is uid 1 and bypasses
    // permission checks; switch to an unprivileged user.
    $editor = User::create([
      'name' => 'editor',
      'uid' => 2,
    ]);
    $editor->save();
    $this->container->get('current_user')->setAccount($editor);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/protected/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_prod',
    );
  }

  /**
   * Refuses an empty root set instead of building an empty package.
   */
  public function testEmptyRootsThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/At least one root is required/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch([], 'staging_a');
  }

  /**
   * Same rule for preview — empty selection isn't valid intent.
   */
  public function testEmptyRootsThrowsOnPreview(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/At least one root is required/');
    $this->container->get(StagingDispatcherInterface::class)->preview([], 'staging_a');
  }

  /**
   * A build exception yields a failed result and log row, not a throw.
   *
   * Build problems (zip corruption, missing entity mid-build, OOM)
   * must produce a clean DispatchResult.error and a 'failed' log row.
   * No exception should escape to the caller: the dispatch contract is
   * "transport/build problems return; configuration problems throw".
   *
   * The builder's message names absolute paths on the server, so the
   * operator and the dispatch log get a generic error, and the detail,
   * with credentials scrubbed, goes only to the site log.
   */
  public function testBuildFailureWritesFailedLogRowAndScrubsMessage(): void {
    $captured = $this->captureStagingLog();
    /** @var StubPackageBuilder $builder */
    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $builder->setNextException(new \RuntimeException(self::BUILD_FAILURE_DETAIL));

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );

    $this->assertFalse($result->isSuccess());
    $this->assertSame('Package build failed. The details have been logged.', $result->error);

    $rows = $this->dispatchLog()->recent(5);
    $this->assertCount(1, $rows);
    $this->assertSame('failed', $rows[0]['status']);
    $this->assertSame($result->error, (string) $rows[0]['error']);

    $this->assertBuildFailureLogged($captured);
  }

  /**
   * A preview whose build fails reports the same generic error.
   */
  public function testPreviewBuildFailureHidesTheDetail(): void {
    $captured = $this->captureStagingLog();
    /** @var StubPackageBuilder $builder */
    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $builder->setNextException(new \RuntimeException(self::BUILD_FAILURE_DETAIL));

    try {
      $this->container->get(StagingDispatcherInterface::class)->preview(
        [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
        'staging_a',
      );
      $this->fail('A failed build previewed.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Package build failed. The details have been logged.', $e->getMessage());
    }

    $this->assertBuildFailureLogged($captured);
  }

  /**
   * Asserts one build failure was logged in full, minus the credentials.
   */
  private function assertBuildFailureLogged(CapturingLogger $captured): void {
    $logged = array_values(array_filter(
      $captured->records,
      static fn (array $record): bool => str_contains($record['message'], 'build failed'),
    ));

    $this->assertCount(1, $logged);
    $this->assertSame('error', $logged[0]['level']);
    $detail = (string) $logged[0]['context']['%msg'];
    $this->assertStringContainsString('/var/www/private/content_graph_staging/outbound', $detail, 'The site log keeps the path.');
    $this->assertStringContainsString('REDACTED', $detail);
    $this->assertStringNotContainsString('hunter2', $detail);
  }

  /**
   * A multi-root batch is rejected when any single root is denied.
   *
   * Partial-package surprise is worse than a clear refusal.
   */
  public function testMultiRootDispatchRefusedWhenOneRootDenied(): void {
    // Two visible nodes + one unpublished node viewed by an editor
    // who lacks 'bypass node access' + 'view own unpublished'.
    $visible1 = Node::create(['type' => 'page', 'title' => 'A']);
    $visible1->save();
    $visible2 = Node::create(['type' => 'page', 'title' => 'B']);
    $visible2->save();
    $hidden = Node::create(['type' => 'page', 'title' => 'Draft', 'status' => 0]);
    $hidden->save();

    // Switch to an unprivileged user — uid 1 bypasses access.
    $editor = User::create(['name' => 'editor_multi', 'uid' => 7]);
    $editor->save();
    $this->container->get('current_user')->setAccount($editor);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Access denied/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [
        ['entity_type' => 'node', 'uuid' => (string) $visible1->uuid()],
        ['entity_type' => 'node', 'uuid' => (string) $hidden->uuid()],
        ['entity_type' => 'node', 'uuid' => (string) $visible2->uuid()],
      ],
      'staging_a',
    );

    // No log row should have been written — refusal happens before
    // the package build is even attempted.
    $this->assertCount(0, $this->dispatchLog()->recent(5));
  }

  /**
   * An insecure destination logs a warning on each dispatch.
   *
   * Insecure destinations are usable but persistently logged so the
   * config doesn't disappear from operator awareness.
   */
  public function testInsecureDestinationFiresWarningPerDispatch(): void {
    StagingDestination::create([
      'id' => 'staging_insecure',
      'label' => 'Insecure',
      'base_url' => 'https://lab.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'insecure_allowed' => TRUE,
    ])->save();

    $captured = $this->captureStagingLog();
    $this->stubRemoteClient()->setNextResponse(['job_uuid' => 'job-i', 'status_token' => 't', 'status_url' => 'u']);
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_insecure',
    );

    $warnings = array_filter(
      $captured->records,
      static fn (array $r): bool => $r['level'] === 'warning'
        && str_contains((string) $r['message'], 'Insecure dispatch'),
    );
    $this->assertNotEmpty($warnings, 'Expected an Insecure dispatch warning to be logged.');
  }

  /**
   * Scrubs credentials from every scheme://user:pass@host in a message.
   *
   * Redacts credentials in any scheme://user:pass@host form, leaves
   * plain URLs alone, and handles multiple credential URLs within a
   * single message.
   */
  public function testScrubMessageHandlesMultipleAndNonHttpsAndCleanUrls(): void {
    // Use the dispatcher's own scrub path by routing a multi-URL
    // error through the transport-failure code path.
    $this->stubRemoteClient()->setNextException(new \RuntimeException(
      'two creds in flight: https://a:1@host.one/x and http://b:2@host.two/y; '
      . 'plus clean https://plain.example.com/ok'
    ));

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );

    $error = (string) $result->error;
    $this->assertStringNotContainsString(':1@', $error);
    $this->assertStringNotContainsString(':2@', $error);
    $this->assertStringContainsString('REDACTED:REDACTED@host.one', $error);
    $this->assertStringContainsString('REDACTED:REDACTED@host.two', $error);
    // The plain URL must survive scrubbing unmodified.
    $this->assertStringContainsString('https://plain.example.com/ok', $error);
  }

  /**
   * A package larger than max_package_bytes is refused before push.
   */
  public function testOversizedPackageIsRefusedBeforePush(): void {
    // Set a tiny cap so the stub's 4-byte package exceeds it.
    $this->config('content_graph_staging.settings')
      ->set('max_package_bytes', 1)
      ->save();
    $this->stubRemoteClient()->setNextResponse(['job_uuid' => 'should-not-get-here']);

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );

    $this->assertFalse($result->isSuccess());
    $this->assertStringContainsString('exceeds configured max_package_bytes', (string) $result->error);
    // Log row should still be written.
    $rows = $this->dispatchLog()->recent(5);
    $this->assertSame('failed', $rows[0]['status']);
  }

  /**
   * Returns the dispatch log service from the container.
   */
  private function dispatchLog(): DispatchLogInterface {
    return $this->container->get(DispatchLogInterface::class);
  }

  /**
   * Attaches a CapturingLogger to the staging logger channel.
   *
   * Lets the test assert what was logged. The channel keeps any
   * previously-registered loggers attached, so this is additive.
   */
  private function captureStagingLog(): CapturingLogger {
    $capture = new CapturingLogger();
    $channel = $this->container->get('logger.channel.content_graph_staging');
    $channel->addLogger($capture);
    return $capture;
  }

  /**
   * Returns the stub async remote client wired into the container.
   */
  private function stubRemoteClient(): StubAsyncRemoteImportClient {
    /** @var StubAsyncRemoteImportClient $stub */
    $stub = $this->container->get(AsyncRemoteImportClientInterface::class);
    return $stub;
  }

}
