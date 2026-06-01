<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;

/**
 * Guzzle implementation of the async outbound HTTP client.
 *
 * Multipart upload streamed from disk so package size isn't bounded
 * by PHP memory. The POST sends the multipart fields documented in
 * AsyncImportController::receive() (package_sha256,
 * request_timestamp, optional request_id, etc.) and returns the
 * decoded 202 body.
 *
 * Strict TLS verification by default. The Drush command flags
 * --insecure are intentionally not threaded through here — if a
 * caller wants insecure HTTP, they pass an HTTP client
 * pre-configured for that, and the operator who provides such a
 * client owns the security consequences (per ADR 0002 §7).
 */
final readonly class AsyncRemoteImportClient implements AsyncRemoteImportClientInterface {

  public function __construct(
    private ClientInterface $httpClient,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function previewAsync(
    string $packagePath,
    string $remoteBaseUrl,
    string $username,
    string $password,
    float $timeoutSeconds = 600.0,
  ): array {
    if (!is_file($packagePath)) {
      throw new \InvalidArgumentException(sprintf('Package not found at %s.', $packagePath));
    }
    $url = rtrim($remoteBaseUrl, '/') . '/content-graph/import-preview';
    $sha256 = hash_file('sha256', $packagePath);
    $stream = Utils::tryFopen($packagePath, 'r');
    $multipart = [
      ['name' => 'package', 'contents' => $stream, 'filename' => basename($packagePath)],
      ['name' => 'package_sha256', 'contents' => $sha256],
      ['name' => 'request_timestamp', 'contents' => (string) time()],
    ];
    try {
      $response = $this->httpClient->request('POST', $url, [
        'auth' => [$username, $password],
        'multipart' => $multipart,
        'timeout' => $timeoutSeconds,
        'http_errors' => FALSE,
        'headers' => ['Accept' => 'application/json'],
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException(sprintf('Preview push to %s failed at transport level: %s', $url, $e->getMessage()), 0, $e);
    }
    $status = $response->getStatusCode();
    $body = $this->decodeJson((string) $response->getBody(), $url);
    if ($status !== 200) {
      $error = is_array($body) ? ($body['error'] ?? 'unknown') : 'unknown';
      $message = is_array($body) ? ($body['message'] ?? '') : '';
      throw new \RuntimeException(sprintf(
        'Preview push to %s rejected (HTTP %d, error=%s): %s',
        $url,
        $status,
        $error,
        $message,
      ));
    }
    return $body;
  }

  /**
   * {@inheritdoc}
   */
  public function postAsync(
    string $packagePath,
    string $remoteBaseUrl,
    string $username,
    string $password,
    ?string $requestId = NULL,
    bool $rollbackOnFailure = TRUE,
    ?string $note = NULL,
    float $timeoutSeconds = 600.0,
  ): array {
    if (!is_file($packagePath)) {
      throw new \InvalidArgumentException(sprintf('Package not found at %s.', $packagePath));
    }
    $url = rtrim($remoteBaseUrl, '/') . '/content-graph/import-async';
    $sha256 = hash_file('sha256', $packagePath);
    $stream = Utils::tryFopen($packagePath, 'r');

    $multipart = [
      [
        'name' => 'package',
        'contents' => $stream,
        'filename' => basename($packagePath),
      ],
      [
        'name' => 'package_sha256',
        'contents' => $sha256,
      ],
      [
        'name' => 'request_timestamp',
        'contents' => (string) time(),
      ],
      [
        'name' => 'rollback_on_failure',
        'contents' => $rollbackOnFailure ? '1' : '0',
      ],
    ];
    if ($requestId !== NULL) {
      $multipart[] = ['name' => 'request_id', 'contents' => $requestId];
    }
    if ($note !== NULL) {
      $multipart[] = ['name' => 'note', 'contents' => $note];
    }

    try {
      $response = $this->httpClient->request('POST', $url, [
        'auth' => [$username, $password],
        'multipart' => $multipart,
        'timeout' => $timeoutSeconds,
        'http_errors' => FALSE,
        'headers' => ['Accept' => 'application/json'],
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException(sprintf('Async push to %s failed at transport level: %s', $url, $e->getMessage()), 0, $e);
    }

    $status = $response->getStatusCode();
    $body = $this->decodeJson((string) $response->getBody(), $url);
    if ($status !== 202 && $status !== 200) {
      $error = is_array($body) ? ($body['error'] ?? 'unknown') : 'unknown';
      $message = is_array($body) ? ($body['message'] ?? '') : '';
      throw new \RuntimeException(sprintf(
        'Async push to %s rejected (HTTP %d, error=%s): %s',
        $url,
        $status,
        $error,
        $message,
      ));
    }
    return $body;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(
    string $remoteBaseUrl,
    string $jobUuid,
    string $statusToken,
    float $timeoutSeconds = 30.0,
  ): array {
    $url = rtrim($remoteBaseUrl, '/') . '/content-graph/import-job/' . rawurlencode($jobUuid);
    try {
      $response = $this->httpClient->request('GET', $url, [
        'headers' => [
          'Accept' => 'application/json',
          'X-Content-Graph-Status-Token' => $statusToken,
        ],
        'timeout' => $timeoutSeconds,
        'http_errors' => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException(sprintf('Status poll to %s failed: %s', $url, $e->getMessage()), 0, $e);
    }
    $status = $response->getStatusCode();
    $body = $this->decodeJson((string) $response->getBody(), $url);
    if ($status !== 200) {
      throw new \RuntimeException(sprintf(
        'Status GET to %s returned HTTP %d (error=%s).',
        $url,
        $status,
        is_array($body) ? ($body['error'] ?? 'unknown') : 'unknown',
      ));
    }
    return $body;
  }

  /**
   * {@inheritdoc}
   */
  public function cancelJob(
    string $remoteBaseUrl,
    string $jobUuid,
    string $statusToken,
    string $username,
    string $password,
    float $timeoutSeconds = 30.0,
  ): array {
    $url = rtrim($remoteBaseUrl, '/') . '/content-graph/import-job/' . rawurlencode($jobUuid);
    try {
      $response = $this->httpClient->request('DELETE', $url, [
        'auth' => [$username, $password],
        'headers' => [
          'Accept' => 'application/json',
          'X-Content-Graph-Status-Token' => $statusToken,
        ],
        'timeout' => $timeoutSeconds,
        'http_errors' => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException(sprintf('Cancel DELETE to %s failed: %s', $url, $e->getMessage()), 0, $e);
    }
    $status = $response->getStatusCode();
    $body = $this->decodeJson((string) $response->getBody(), $url);
    if ($status !== 200) {
      throw new \RuntimeException(sprintf(
        'Cancel DELETE to %s returned HTTP %d (error=%s).',
        $url,
        $status,
        is_array($body) ? ($body['error'] ?? 'unknown') : 'unknown',
      ));
    }
    return $body;
  }

  /**
   * Decodes a JSON body, throwing a descriptive error on parse failure.
   */
  private function decodeJson(string $body, string $url): array {
    try {
      $decoded = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \RuntimeException(sprintf('Remote %s returned non-JSON body: %s', $url, $e->getMessage()), 0, $e);
    }
    return is_array($decoded) ? $decoded : [];
  }

}
