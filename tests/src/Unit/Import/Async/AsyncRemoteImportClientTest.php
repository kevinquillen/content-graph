<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Import\Async;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the async outbound HTTP client.
 *
 * The receiver's inbound handling is covered by AsyncImportControllerTest;
 * this suite pins the client's OUTBOUND shape, which nothing else exercises:
 * HTTP verb, URL, auth, multipart fields, the status-token header, and the
 * error handling on non-success responses and non-JSON bodies. The Guzzle
 * client is mocked so the assertions run without a real remote.
 */
#[Group('content_graph')]
final class AsyncRemoteImportClientTest extends TestCase {

  /**
   * Absolute path to a real on-disk package the client can stream.
   */
  private string $packagePath;

  /**
   * The most recent request the mocked client observed.
   *
   * @var array{method: string, uri: string, options: array<string, mixed>}|null
   */
  private ?array $lastRequest = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->lastRequest = NULL;
    $path = tempnam(sys_get_temp_dir(), 'cg_pkg_');
    if ($path === FALSE) {
      $this->fail('Could not create a temporary package file.');
    }
    file_put_contents($path, 'PK-fake-zip-bytes');
    $this->packagePath = $path;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (is_file($this->packagePath)) {
      unlink($this->packagePath);
    }
    parent::tearDown();
  }

  /**
   * PostAsync POSTs multipart with auth and returns the decoded ticket.
   */
  public function testPostAsyncSendsMultipartAndReturnsTicket(): void {
    $ticket = [
      'job_uuid' => 'job-1',
      'status_token' => 'tok-1',
      'status_url' => 'https://target.example.com/content-graph/import-job/job-1',
    ];
    $client = $this->clientReturning(new Response(202, [], json_encode($ticket)));

    $result = $client->postAsync(
      $this->packagePath,
      'https://target.example.com/',
      'importer-bot',
      'secret',
    );

    $this->assertSame($ticket, $result);
    $this->assertNotNull($this->lastRequest);
    $this->assertSame('POST', $this->lastRequest['method']);
    $this->assertSame(
      'https://target.example.com/content-graph/import-async',
      $this->lastRequest['uri'],
      'Trailing slash on the base URL is normalized, endpoint appended.',
    );
    $options = $this->lastRequest['options'];
    $this->assertSame(['importer-bot', 'secret'], $options['auth']);
    $this->assertFalse($options['http_errors'], 'Client reads status codes itself; Guzzle must not throw.');
    $this->assertSame('application/json', $options['headers']['Accept']);

    $fields = $this->fieldsByName($options['multipart']);
    $this->assertArrayHasKey('package', $fields);
    $this->assertIsResource($fields['package']['contents'], 'Package is streamed from disk, not buffered.');
    $this->assertSame(basename($this->packagePath), $fields['package']['filename']);
    $this->assertSame(hash_file('sha256', $this->packagePath), $fields['package_sha256']['contents']);
    $this->assertMatchesRegularExpression('/^\d+$/', (string) $fields['request_timestamp']['contents']);
    $this->assertSame('1', $fields['rollback_on_failure']['contents'], 'rollbackOnFailure defaults to TRUE.');
    $this->assertArrayNotHasKey('request_id', $fields);
    $this->assertArrayNotHasKey('note', $fields);
  }

  /**
   * Optional request_id + note are forwarded; rollback FALSE serializes to 0.
   */
  public function testPostAsyncForwardsOptionalFields(): void {
    $client = $this->clientReturning(new Response(202, [], json_encode(['job_uuid' => 'j'])));

    $client->postAsync(
      $this->packagePath,
      'https://target.example.com',
      'u',
      'p',
      requestId: 'idem-key-123',
      rollbackOnFailure: FALSE,
      note: 'feature/x RC',
    );

    $fields = $this->fieldsByName($this->lastRequest['options']['multipart']);
    $this->assertSame('idem-key-123', $fields['request_id']['contents']);
    $this->assertSame('feature/x RC', $fields['note']['contents']);
    $this->assertSame('0', $fields['rollback_on_failure']['contents']);
  }

  /**
   * A non-202/200 response surfaces the remote error/message in the throw.
   */
  public function testPostAsyncThrowsOnRemoteRejection(): void {
    $client = $this->clientReturning(new Response(400, [], json_encode([
      'error' => 'sha256_mismatch',
      'message' => 'digest did not match',
    ])));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('sha256_mismatch');
    $client->postAsync($this->packagePath, 'https://target.example.com', 'u', 'p');
  }

  /**
   * A transport-level Guzzle failure is wrapped as a RuntimeException.
   */
  public function testPostAsyncWrapsTransportFailure(): void {
    $client = new AsyncRemoteImportClient($this->throwingClient(new TransferException('connection refused')));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('transport level');
    $client->postAsync($this->packagePath, 'https://target.example.com', 'u', 'p');
  }

  /**
   * A missing package path fails before any HTTP call.
   */
  public function testPostAsyncRejectsMissingPackage(): void {
    $client = new AsyncRemoteImportClient($this->createMock(ClientInterface::class));

    $this->expectException(\InvalidArgumentException::class);
    $client->postAsync('/nonexistent/path.zip', 'https://target.example.com', 'u', 'p');
  }

  /**
   * PreviewAsync targets the preview endpoint and returns the planner body.
   */
  public function testPreviewAsyncTargetsPreviewEndpoint(): void {
    $planner = ['package_uuid' => 'pkg-1', 'can_apply' => TRUE, 'items' => []];
    $client = $this->clientReturning(new Response(200, [], json_encode($planner)));

    $result = $client->previewAsync($this->packagePath, 'https://target.example.com', 'u', 'p');

    $this->assertSame($planner, $result);
    $this->assertSame('POST', $this->lastRequest['method']);
    $this->assertSame('https://target.example.com/content-graph/import-preview', $this->lastRequest['uri']);
  }

  /**
   * PreviewAsync throws on any non-200.
   */
  public function testPreviewAsyncThrowsOnNon200(): void {
    $client = $this->clientReturning(new Response(422, [], json_encode(['error' => 'preflight_failed'])));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('preflight_failed');
    $client->previewAsync($this->packagePath, 'https://target.example.com', 'u', 'p');
  }

  /**
   * GetStatus GETs with the status-token header and no basic auth.
   */
  public function testGetStatusUsesTokenHeaderWithoutAuth(): void {
    $status = ['status' => 'processing', 'progress_current' => 3, 'progress_total' => 10];
    $client = $this->clientReturning(new Response(200, [], json_encode($status)));

    $result = $client->getStatus('https://target.example.com', 'job-42', 'the-token');

    $this->assertSame($status, $result);
    $this->assertSame('GET', $this->lastRequest['method']);
    $this->assertSame('https://target.example.com/content-graph/import-job/job-42', $this->lastRequest['uri']);
    $options = $this->lastRequest['options'];
    $this->assertSame('the-token', $options['headers']['X-Content-Graph-Status-Token']);
    $this->assertArrayNotHasKey('auth', $options, 'Status polling is gated by the token, not basic auth.');
  }

  /**
   * The job uuid is URL-encoded into the status path.
   */
  public function testGetStatusEncodesJobUuidInPath(): void {
    $client = $this->clientReturning(new Response(200, [], json_encode(['status' => 'queued'])));

    $client->getStatus('https://target.example.com', 'a/b c', 'tok');

    $this->assertSame(
      'https://target.example.com/content-graph/import-job/a%2Fb%20c',
      $this->lastRequest['uri'],
    );
  }

  /**
   * GetStatus throws when the remote returns a non-200.
   */
  public function testGetStatusThrowsOnNon200(): void {
    $client = $this->clientReturning(new Response(403, [], json_encode(['error' => 'bad_token'])));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('bad_token');
    $client->getStatus('https://target.example.com', 'job-1', 'wrong');
  }

  /**
   * CancelJob DELETEs with both basic auth and the status-token header.
   */
  public function testCancelJobUsesDeleteWithAuthAndToken(): void {
    $client = $this->clientReturning(new Response(200, [], json_encode([
      'job_uuid' => 'job-9',
      'status' => 'cancelled',
    ])));

    $result = $client->cancelJob('https://target.example.com', 'job-9', 'tok', 'u', 'p');

    $this->assertSame('cancelled', $result['status']);
    $this->assertSame('DELETE', $this->lastRequest['method']);
    $this->assertSame('https://target.example.com/content-graph/import-job/job-9', $this->lastRequest['uri']);
    $options = $this->lastRequest['options'];
    $this->assertSame(['u', 'p'], $options['auth']);
    $this->assertSame('tok', $options['headers']['X-Content-Graph-Status-Token']);
  }

  /**
   * CancelJob throws when the remote returns a non-200.
   */
  public function testCancelJobThrowsOnNon200(): void {
    $client = $this->clientReturning(new Response(409, [], json_encode(['error' => 'not_cancellable'])));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('not_cancellable');
    $client->cancelJob('https://target.example.com', 'job-1', 'tok', 'u', 'p');
  }

  /**
   * A non-JSON body from the remote is reported as such, not swallowed.
   */
  public function testNonJsonBodyThrows(): void {
    $client = $this->clientReturning(new Response(200, [], '<html>gateway timeout</html>'));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('non-JSON');
    $client->getStatus('https://target.example.com', 'job-1', 'tok');
  }

  /**
   * Builds a client whose mock captures the request and returns $response.
   */
  private function clientReturning(Response $response): AsyncRemoteImportClient {
    $http = $this->createMock(ClientInterface::class);
    $http->method('request')->willReturnCallback(
      function (string $method, $uri = '', array $options = []) use ($response) {
        $this->lastRequest = [
          'method' => $method,
          'uri' => (string) $uri,
          'options' => $options,
        ];
        return $response;
      },
    );
    return new AsyncRemoteImportClient($http);
  }

  /**
   * Builds a Guzzle client whose request() always throws $e.
   */
  private function throwingClient(\Throwable $e): ClientInterface {
    $http = $this->createMock(ClientInterface::class);
    $http->method('request')->willThrowException($e);
    return $http;
  }

  /**
   * Indexes a Guzzle multipart array by field name for assertions.
   *
   * @param list<array{name: string, contents: mixed, filename?: string}> $multipart
   *   The raw Guzzle multipart field list.
   *
   * @return array<string, array{name: string, contents: mixed, filename?: string}>
   *   The multipart fields keyed by field name.
   */
  private function fieldsByName(array $multipart): array {
    $byName = [];
    foreach ($multipart as $field) {
      $byName[$field['name']] = $field;
    }
    return $byName;
  }

}
