<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_remote\Kernel;

use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\content_graph_remote\Controller\AsyncImportController;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Covers the AsyncImportController contract.
 *
 * Each test maps to one or more security commitments in
 * docs/decisions/0002-async-pipeline-security-posture.md. If a test
 * here fails, an ADR commitment has regressed and the fix is to
 * restore the guarantee, not to relax the test.
 */
#[Group('content_graph')]
#[Group('content_graph_remote')]
final class AsyncImportControllerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_remote',
    'system',
    'user',
  ];

  private AsyncImportController $controller;

  private ImportJobStoreInterface $store;

  private string $tempZipPath;

  private string $privateRealDir = '';

  /**
   * {@inheritdoc}
   *
   * Set `file_private_path` here (after bootKernel initializes
   * Settings, before module install runs) so the private:// stream
   * wrapper is registered the first time FileSystem services touch
   * it. The original setUp()-body placement landed the setting too
   * late and triggered "Unable to find the wrapper 'private'"
   * warnings from internal is_dir() / is_writable() calls.
   *
   * sys_get_temp_dir() rather than $this->siteDirectory: the
   * controller calls UploadedFile::move() + ZipArchive operations
   * which can't read vfs:// paths. Real disk keeps the receive +
   * apply round-trip exercisable. Cleanup happens in tearDown().
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->privateRealDir = sys_get_temp_dir() . '/cg-async-private-' . bin2hex(random_bytes(6));
    if (!is_dir($this->privateRealDir)) {
      mkdir($this->privateRealDir, 0775, TRUE);
    }
    $this->setSetting('file_private_path', $this->privateRealDir);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
      'content_graph_import_log',
      'content_graph_import_job',
    ]);
    $this->installEntitySchema('user');
    $this->store = $this->container->get(ImportJobStoreInterface::class);
    $this->controller = AsyncImportController::create($this->container);

    // Build a small valid zip on disk for upload simulation. The
    // controller only verifies its sha256 — apply-side validation
    // happens in the worker, out of scope for HTTP tests.
    $this->tempZipPath = tempnam(sys_get_temp_dir(), 'cg-async-test-') . '.zip';
    $zip = new \ZipArchive();
    $zip->open($this->tempZipPath, \ZipArchive::CREATE);
    $zip->addFromString('manifest.json', json_encode(['schema' => 'test/v1']));
    $zip->close();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (file_exists($this->tempZipPath)) {
      @unlink($this->tempZipPath);
    }
    if ($this->privateRealDir !== '' && is_dir($this->privateRealDir)) {
      foreach (glob($this->privateRealDir . '/*') ?: [] as $f) {
        if (is_file($f)) {
          @unlink($f);
        }
      }
      @rmdir($this->privateRealDir);
    }
    parent::tearDown();
  }

  /**
   * Happy path: valid POST → 202 with job_uuid + status_token.
   */
  public function testReceiveAcceptsValidPostAndEnqueuesJob(): void {
    // Capture zip size BEFORE the upload — UploadedFile->move()
    // consumes the temp file, so post-receive filesize() returns FALSE.
    $expectedSize = filesize($this->tempZipPath);
    $response = $this->controller->receive($this->buildPostRequest());
    $this->assertSame(202, $response->getStatusCode());
    $payload = json_decode($response->getContent(), TRUE);
    $this->assertArrayHasKey('job_uuid', $payload);
    $this->assertArrayHasKey('status_token', $payload);
    $this->assertSame(64, strlen($payload['status_token']));
    $this->assertSame($expectedSize, $payload['package_size']);
    $this->assertStringContainsString('/content-graph/import-job/', $payload['status_url']);

    // Verify the row landed in the store with the expected shape.
    $job = $this->store->load($payload['job_uuid']);
    $this->assertNotNull($job);
    $this->assertSame(ImportJobStatus::Queued, $job->status);
    $this->assertNotEmpty($job->packageUri);
  }

  /**
   * Missing package field → 400.
   */
  public function testReceiveRejectsMissingPackage(): void {
    $request = Request::create('/content-graph/import-async', 'POST', [
      'package_sha256' => hash_file('sha256', $this->tempZipPath),
      'request_timestamp' => (string) time(),
    ]);
    $response = $this->controller->receive($request);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('missing_package', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * Malformed sha256 (not 64 hex) → 400 invalid_sha256.
   */
  public function testReceiveRejectsMalformedSha256(): void {
    $response = $this->controller->receive($this->buildPostRequest(packageSha256: 'not-a-hash'));
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('invalid_sha256', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * Hash mismatch on the persisted file → 422 sha256_mismatch.
   *
   * ADR 0002 §1 transport integrity: the server recomputes; mismatch
   * could be transport corruption OR tamper; either way refuse.
   */
  public function testReceiveRejectsMismatchedSha256(): void {
    $bogusHash = str_repeat('0', 64);
    $response = $this->controller->receive($this->buildPostRequest(packageSha256: $bogusHash));
    $this->assertSame(422, $response->getStatusCode());
    $this->assertSame('sha256_mismatch', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * Missing timestamp → 400 missing_timestamp.
   */
  public function testReceiveRejectsMissingTimestamp(): void {
    // Construct directly here — the helper would substitute time() for
    // a NULL timestamp, so we'd be testing "has timestamp" rather than
    // "omitted timestamp."
    $uploaded = new UploadedFile($this->tempZipPath, 'package.zip', 'application/zip', NULL, TRUE);
    $request = Request::create('/content-graph/import-async', 'POST', [
      'package_sha256' => hash_file('sha256', $this->tempZipPath),
    ], [], ['package' => $uploaded]);
    $response = $this->controller->receive($request);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('missing_timestamp', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * Timestamp outside the replay window → 422 replay_window_exceeded.
   *
   * ADR 0002 §2: defense in depth alongside HTTPS + request_id dedup.
   * A captured POST sat past the window must be structurally rejected.
   */
  public function testReceiveRejectsTimestampOutsideReplayWindow(): void {
    $oneDayAgo = time() - 86400;
    $response = $this->controller->receive($this->buildPostRequest(timestamp: $oneDayAgo));
    $this->assertSame(422, $response->getStatusCode());
    $this->assertSame('replay_window_exceeded', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * request_id present but malformed → 400.
   */
  public function testReceiveRejectsMalformedRequestId(): void {
    $response = $this->controller->receive($this->buildPostRequest(requestId: "\x01\x02\x03binary"));
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('invalid_request_id', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * Same request_id twice → second returns 200 with the first's job_uuid.
   *
   * ADR 0002 §2: idempotency contract. Editor double-clicks must not
   * enqueue twice. The second response has the SAME job_uuid as the
   * first.
   */
  public function testRequestIdDedupReturnsExistingJob(): void {
    $firstResponse = $this->controller->receive($this->buildPostRequest(requestId: 'editor-click-abc'));
    $this->assertSame(202, $firstResponse->getStatusCode());
    $first = json_decode($firstResponse->getContent(), TRUE);

    // Need a fresh zip on disk for the second POST since the first
    // upload was consumed by move(). Re-build a copy.
    $this->rebuildTempZip();
    $secondResponse = $this->controller->receive($this->buildPostRequest(requestId: 'editor-click-abc'));
    $this->assertSame(200, $secondResponse->getStatusCode(), 'Dedup hit returns 200 (not 202).');
    $second = json_decode($secondResponse->getContent(), TRUE);
    $this->assertSame($first['job_uuid'], $second['job_uuid'], 'Same request_id → same job_uuid.');
  }

  /**
   * GET status with missing/wrong token → 403, constant-time.
   *
   * ADR 0002 §5: token compared with hash_equals(); response shape
   * must NOT reveal whether the uuid was valid or just the token.
   */
  public function testStatusRejectsWrongToken(): void {
    $postResponse = $this->controller->receive($this->buildPostRequest());
    $payload = json_decode($postResponse->getContent(), TRUE);

    $request = Request::create('/content-graph/import-job/' . $payload['job_uuid'], 'GET');
    $request->headers->set('X-Content-Graph-Status-Token', str_repeat('0', 64));
    $response = $this->controller->status($payload['job_uuid'], $request);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame('forbidden', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * GET status with correct token → 200 with state payload.
   */
  public function testStatusAcceptsCorrectToken(): void {
    $postResponse = $this->controller->receive($this->buildPostRequest());
    $payload = json_decode($postResponse->getContent(), TRUE);

    $request = Request::create('/content-graph/import-job/' . $payload['job_uuid'], 'GET');
    $request->headers->set('X-Content-Graph-Status-Token', $payload['status_token']);
    $response = $this->controller->status($payload['job_uuid'], $request);
    $this->assertSame(200, $response->getStatusCode());
    $statusPayload = json_decode($response->getContent(), TRUE);
    $this->assertSame($payload['job_uuid'], $statusPayload['job_uuid']);
    $this->assertSame('queued', $statusPayload['status']);
    // status_token must NEVER be echoed back from the status endpoint.
    $this->assertArrayNotHasKey('status_token', $statusPayload);
  }

  /**
   * GET status for unknown uuid → 404.
   */
  public function testStatusReturns404ForUnknownJob(): void {
    $request = Request::create('/content-graph/import-job/does-not-exist', 'GET');
    $request->headers->set('X-Content-Graph-Status-Token', str_repeat('0', 64));
    $response = $this->controller->status('does-not-exist', $request);
    $this->assertSame(404, $response->getStatusCode());
  }

  /**
   * DELETE on a queued job cancels successfully.
   */
  public function testCancelTransitionsQueuedJobToFailed(): void {
    $postResponse = $this->controller->receive($this->buildPostRequest());
    $payload = json_decode($postResponse->getContent(), TRUE);

    $request = Request::create('/content-graph/import-job/' . $payload['job_uuid'], 'DELETE');
    $request->headers->set('X-Content-Graph-Status-Token', $payload['status_token']);
    $response = $this->controller->cancel($payload['job_uuid'], $request);
    $this->assertSame(200, $response->getStatusCode());

    $job = $this->store->load($payload['job_uuid']);
    $this->assertSame(ImportJobStatus::Failed, $job->status);
    $this->assertSame('cancelled', $job->failureKind);
  }

  /**
   * DELETE on a non-queued job → 409.
   */
  public function testCancelRefusesProcessingJob(): void {
    $postResponse = $this->controller->receive($this->buildPostRequest());
    $payload = json_decode($postResponse->getContent(), TRUE);
    // Simulate a worker claim.
    $this->store->markProcessing($payload['job_uuid']);

    $request = Request::create('/content-graph/import-job/' . $payload['job_uuid'], 'DELETE');
    $request->headers->set('X-Content-Graph-Status-Token', $payload['status_token']);
    $response = $this->controller->cancel($payload['job_uuid'], $request);
    $this->assertSame(409, $response->getStatusCode());
    $this->assertSame('not_cancellable', json_decode($response->getContent(), TRUE)['error']);
  }

  /**
   * operator_uuid is NOT authoritative for authorization.
   *
   * ADR 0002 §6: even if the client claims operator_uuid X, the row's
   * received_by_uid is the actual authenticated Drupal user id. Any
   * permission check downstream uses received_by_uid, never
   * operator_uuid.
   */
  public function testOperatorUuidIsAuditOnlyNotAuthorization(): void {
    // The value is recorded verbatim for audit but never gates
    // authorization. A real UUID is used because the controller now
    // enforces shape on the audit field (see
    // testInvalidOperatorUuidIsRejected); the security point —
    // received_by_uid is the authoritative principal — is unchanged.
    $claimedUuid = '00000000-0000-4000-8000-000000000001';
    $response = $this->controller->receive($this->buildPostRequest(operatorUuid: $claimedUuid));
    $payload = json_decode($response->getContent(), TRUE);
    $job = $this->store->load($payload['job_uuid']);
    $this->assertSame($claimedUuid, $job->operatorUuid, 'operator_uuid recorded for audit.');
    // The current user in kernel tests is anonymous (uid=0); the
    // controller correctly stored received_by_uid=NULL rather than
    // trusting the client-supplied operator_uuid as the authorization
    // principal.
    $this->assertNotSame($claimedUuid, (string) $job->receivedByUid);
  }

  /**
   * `operator_uuid` is audit data that lands in the admin import-jobs
   * table. Drupal's `#type: table` auto-escapes cell content today,
   * but defense in depth: the receiver rejects non-UUID values at the
   * boundary so a future render-path change to `#markup` /
   * `#allowed_tags` can't introduce XSS through this field.
   */
  public function testInvalidOperatorUuidIsRejected(): void {
    $response = $this->controller->receive(
      $this->buildPostRequest(operatorUuid: '<script>alert(1)</script>'),
    );
    $this->assertSame(400, $response->getStatusCode());
    $payload = json_decode($response->getContent(), TRUE);
    $this->assertSame('invalid_operator_uuid', $payload['error']);
  }

  /**
   * Empty / absent `operator_uuid` is legitimate — the field is
   * optional. Receiver must accept omission without complaint.
   */
  public function testEmptyOperatorUuidIsAcceptedAsNull(): void {
    // No operator_uuid in the multipart at all.
    $response = $this->controller->receive($this->buildPostRequest());
    $this->assertSame(202, $response->getStatusCode());
    $payload = json_decode($response->getContent(), TRUE);
    $job = $this->store->load($payload['job_uuid']);
    $this->assertNull($job->operatorUuid);
  }

  /**
   * HTML-bearing notes are stripped on receive; the stored value is
   * plain text. Output paths (admin table, status payload) today
   * rely on Drupal's auto-escape, but the storage invariant
   * guarantees no tags survive the boundary regardless of where the
   * value is rendered.
   */
  public function testNoteIsStrippedOfHtml(): void {
    $response = $this->controller->receive(
      $this->buildPostRequest(note: 'click <script>alert(1)</script> here'),
    );
    $this->assertSame(202, $response->getStatusCode());
    $payload = json_decode($response->getContent(), TRUE);
    $job = $this->store->load($payload['job_uuid']);
    $this->assertSame('click alert(1) here', $job->note);
  }

  /**
   * A note that's all-tags after stripping reduces to `NULL` rather
   * than persisting an empty string — keeps the column semantics
   * "either content or absent."
   */
  public function testNoteThatIsOnlyTagsBecomesNull(): void {
    $response = $this->controller->receive(
      $this->buildPostRequest(note: '<b></b><i></i>'),
    );
    $this->assertSame(202, $response->getStatusCode());
    $payload = json_decode($response->getContent(), TRUE);
    $job = $this->store->load($payload['job_uuid']);
    $this->assertNull($job->note);
  }

  /**
   * Builds a POST request with overridable fields.
   *
   * Defaults to a valid request; tests vary one field at a time
   * to exercise specific validation paths.
   */
  private function buildPostRequest(
    ?int $timestamp = NULL,
    ?string $packageSha256 = NULL,
    ?string $requestId = NULL,
    ?string $operatorUuid = NULL,
    ?string $note = NULL,
  ): Request {
    $timestamp ??= time();
    $packageSha256 ??= hash_file('sha256', $this->tempZipPath);
    $params = [
      'package_sha256' => $packageSha256,
      'request_timestamp' => (string) $timestamp,
    ];
    if ($requestId !== NULL) {
      $params['request_id'] = $requestId;
    }
    if ($operatorUuid !== NULL) {
      $params['operator_uuid'] = $operatorUuid;
    }
    if ($note !== NULL) {
      $params['note'] = $note;
    }
    // Symfony's test UploadedFile constructor takes a real path and
    // emulates the upload by moving it. We pass test=TRUE so PHP's
    // is_uploaded_file() check is bypassed in tests.
    $uploaded = new UploadedFile(
      $this->tempZipPath,
      'package.zip',
      'application/zip',
      NULL,
      TRUE,
    );
    $files = ['package' => $uploaded];
    return Request::create('/content-graph/import-async', 'POST', $params, [], $files);
  }

  /**
   * Rebuilds the temp zip after a previous POST consumed (moved) it.
   */
  private function rebuildTempZip(): void {
    if (file_exists($this->tempZipPath)) {
      @unlink($this->tempZipPath);
    }
    $zip = new \ZipArchive();
    $zip->open($this->tempZipPath, \ZipArchive::CREATE);
    $zip->addFromString('manifest.json', json_encode(['schema' => 'test/v1']));
    $zip->close();
  }

}
