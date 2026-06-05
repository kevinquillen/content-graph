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
    'field',
    'text',
    'filter',
    'node',
    'key',
    'content_graph',
    'content_graph_staging',
  ];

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

  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('node_type');
    \Drupal\node\Entity\NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // Switch to user 1 so the access check passes; the dispatcher
    // invokes EntityInterface::access() against current_user.
    $admin = \Drupal\user\Entity\User::create([
      'name' => 'admin',
      'uid' => 1,
    ]);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);

    $node = \Drupal\node\Entity\Node::create([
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
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_b',
    );
  }

  public function testMissingRootEntityThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Root not found/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => '00000000-0000-0000-0000-000000000000']],
      'staging_a',
    );
  }

  public function testAnonymousUserCannotDispatch(): void {
    // Switch to anonymous; node access denies view for unpublished
    // or non-public content. The page node we created is published,
    // so it would normally be viewable — to make the test deterministic
    // we explicitly use an unpublished node.
    $unpublished = \Drupal\node\Entity\Node::create([
      'type' => 'page',
      'title' => 'Draft',
      'status' => 0,
    ]);
    $unpublished->save();

    $anon = new \Drupal\Core\Session\AnonymousUserSession();
    $this->container->get('current_user')->setAccount($anon);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Access denied/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => (string) $unpublished->uuid()]],
      'staging_a',
    );
  }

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

  public function testPreviewAppliesAccessAndProtectedChecks(): void {
    // Anonymous user, unpublished node — access check refuses
    // exactly like dispatch() does.
    $unpublished = \Drupal\node\Entity\Node::create([
      'type' => 'page',
      'title' => 'Draft',
      'status' => 0,
    ]);
    $unpublished->save();
    $anon = new \Drupal\Core\Session\AnonymousUserSession();
    $this->container->get('current_user')->setAccount($anon);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Access denied/');
    $this->container->get(StagingDispatcherInterface::class)->preview(
      [['entity_type' => 'node', 'uuid' => (string) $unpublished->uuid()]],
      'staging_a',
    );
  }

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
    $editor = \Drupal\user\Entity\User::create([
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
   * Empty roots are nonsensical for a dispatch; refuse loudly rather
   * than silently building an empty package and pushing it.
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
   * Build exception (zip corruption, missing entity mid-build, OOM)
   * must produce a clean DispatchResult.error and a 'failed' log row.
   * No exception should escape to the caller — the dispatch contract
   * is "transport/build problems return; configuration problems throw".
   */
  public function testBuildFailureWritesFailedLogRowAndScrubsMessage(): void {
    /** @var StubPackageBuilder $builder */
    $builder = $this->container->get(ContentPackageBuilderInterface::class);
    $builder->setNextException(new \RuntimeException(
      'build failed: leaked auth https://editor:hunter2@build.internal/zip'
    ));

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
    );

    $this->assertFalse($result->isSuccess());
    $this->assertNotNull($result->error);
    $this->assertStringContainsString('Package build failed', $result->error);
    // Credential in the source error must not survive into the
    // returned result (it would have hit the dispatch log otherwise).
    $this->assertStringNotContainsString('hunter2', $result->error);
    $this->assertStringContainsString('REDACTED', $result->error);

    $rows = $this->dispatchLog()->recent(5);
    $this->assertCount(1, $rows);
    $this->assertSame('failed', $rows[0]['status']);
    $this->assertStringNotContainsString('hunter2', (string) $rows[0]['error']);
  }

  /**
   * Multi-root dispatch must reject the entire batch when ANY root
   * fails the access check. Partial-package surprise is worse than
   * a clear refusal.
   */
  public function testMultiRootDispatchRefusedWhenOneRootDenied(): void {
    // Two visible nodes + one unpublished node viewed by an editor
    // who lacks 'bypass node access' + 'view own unpublished'.
    $visible1 = \Drupal\node\Entity\Node::create(['type' => 'page', 'title' => 'A']);
    $visible1->save();
    $visible2 = \Drupal\node\Entity\Node::create(['type' => 'page', 'title' => 'B']);
    $visible2->save();
    $hidden = \Drupal\node\Entity\Node::create(['type' => 'page', 'title' => 'Draft', 'status' => 0]);
    $hidden->save();

    // Switch to an unprivileged user — uid 1 bypasses access.
    $editor = \Drupal\user\Entity\User::create(['name' => 'editor_multi', 'uid' => 7]);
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
   * Insecure destinations are usable but persistently logged so the
   * config doesn't disappear from operator awareness. Verifies the
   * warning fires once per dispatch.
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
        && str_contains((string) $r['message'], 'Permissive transport'),
    );
    $this->assertNotEmpty($warnings, 'Expected a Permissive transport warning to be logged.');
  }

  /**
   * Plaintext HTTP destinations are refused at dispatch time even if
   * config sync (or direct YAML edits) bypassed the form's validator.
   * Mirrors the form-level rejection so an attacker editing config
   * out-of-band can't sneak Basic Auth + content closures onto the
   * wire in cleartext.
   */
  public function testPlaintextHttpDestinationIsRefusedAtDispatch(): void {
    // Save directly via the entity API to simulate config sync —
    // the form's validateForm() never runs in this path.
    StagingDestination::create([
      'id' => 'staging_plain',
      'label' => 'Plain HTTP',
      'base_url' => 'http://prod.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'insecure_allowed' => FALSE,
    ])->save();

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Plaintext http:\/\/ destinations require/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_plain',
    );
  }

  /**
   * Even with `insecure_allowed=TRUE`, a non-local plaintext host
   * is refused. The flag only lifts TLS for local-dev environments
   * where TLS isn't possible — it never permits cleartext to a
   * public host.
   */
  public function testInsecureFlagDoesNotPermitPublicHttpHost(): void {
    StagingDestination::create([
      'id' => 'staging_public_insecure',
      'label' => 'Public Insecure',
      'base_url' => 'http://prod.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'insecure_allowed' => TRUE,
    ])->save();

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/only permitted for local-development hosts/');
    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_public_insecure',
    );
  }

  /**
   * Local-dev plaintext (e.g. `http://content-graph.ddev.site`) is
   * permitted when the flag is set — that's the legitimate use case.
   */
  public function testLocalDevPlaintextIsPermittedWithInsecureFlag(): void {
    StagingDestination::create([
      'id' => 'staging_local',
      'label' => 'Local DDEV',
      'base_url' => 'http://content-graph.ddev.site',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
      'insecure_allowed' => TRUE,
    ])->save();

    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-local',
      'status_token' => 't',
      'status_url' => 'u',
    ]);

    $result = $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_local',
    );
    $this->assertTrue($result->isSuccess());
  }

  /**
   * Preview applies the same transport policy as dispatch — would
   * leak the same Basic Auth creds on plaintext otherwise.
   */
  public function testPreviewAlsoRefusesPlaintextHttp(): void {
    StagingDestination::create([
      'id' => 'staging_plain_preview',
      'label' => 'Plain Preview',
      'base_url' => 'http://prod.example.com',
      'auth_username' => 'editor',
      'key_id' => 'stg_pwd',
    ])->save();

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessageMatches('/Preview denied for destination/');
    $this->container->get(StagingDispatcherInterface::class)->preview(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_plain_preview',
    );
  }

  /**
   * Source-side defense in depth: `DispatchLog::record` strips HTML
   * tags from the note before storage so the column never holds
   * markup. Mirrors `AsyncImportController::sanitizeNote` on the
   * receiver. Admin render paths rely on Drupal's auto-escape today;
   * the strip ensures any future render-path change can't introduce
   * XSS through stored notes.
   */
  public function testDispatchLogStripsHtmlFromNote(): void {
    $this->stubRemoteClient()->setNextResponse([
      'job_uuid' => 'job-note',
      'status_token' => 't',
      'status_url' => 'u',
    ]);

    $this->container->get(StagingDispatcherInterface::class)->dispatch(
      [['entity_type' => 'node', 'uuid' => $this->nodeUuid]],
      'staging_a',
      'click <script>alert(1)</script> here',
    );

    $rows = $this->dispatchLog()->recent(5);
    $this->assertCount(1, $rows);
    $this->assertSame('click alert(1) here', $rows[0]['note']);
    $this->assertStringNotContainsString('<script>', (string) $rows[0]['note']);
  }

  /**
   * `scrubMessage` should redact credentials in any scheme://user:pass@host
   * form, leave plain URLs alone, and handle multiple credential URLs
   * within a single message.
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

  private function dispatchLog(): DispatchLogInterface {
    return $this->container->get(DispatchLogInterface::class);
  }

  /**
   * Attaches a CapturingLogger to the staging logger channel so the
   * test can assert what was logged. The channel keeps any
   * previously-registered loggers attached, so this is additive.
   */
  private function captureStagingLog(): CapturingLogger {
    $capture = new CapturingLogger();
    $channel = $this->container->get('logger.channel.content_graph_staging');
    $channel->addLogger($capture);
    return $capture;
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
