<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;

/**
 * Guzzle-backed HTTP push client.
 *
 * Multipart upload is streamed from disk so a 5 GB package does not
 * pin 5 GB of PHP memory. The remote site receives one form field
 * named "package" (the zip bytes) plus "rollback_on_failure" (1/0).
 *
 * No retry, no resumable upload in V1. If the operator's link is
 * lossy, lean on chunked output (cgxp --chunk-size=...) to ship many
 * smaller packages instead of one large one.
 */
final readonly class RemoteImportClient implements RemoteImportClientInterface {

  public function __construct(
    private ClientInterface $httpClient,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function push(
    string $packagePath,
    string $remoteBaseUrl,
    string $username,
    string $password,
    bool $rollbackOnFailure = TRUE,
    float $timeoutSeconds = 600.0,
  ): array {
    if (!is_file($packagePath)) {
      throw new \InvalidArgumentException(sprintf('Package not found at %s.', $packagePath));
    }

    $url = rtrim($remoteBaseUrl, '/') . '/content-graph/import';
    $stream = Utils::tryFopen($packagePath, 'r');

    try {
      $response = $this->httpClient->request('POST', $url, [
        'auth' => [$username, $password],
        'multipart' => [
          [
            'name' => 'package',
            'contents' => $stream,
            'filename' => basename($packagePath),
          ],
          [
            'name' => 'rollback_on_failure',
            'contents' => $rollbackOnFailure ? '1' : '0',
          ],
        ],
        'timeout' => $timeoutSeconds,
        // Accept any 2xx/4xx/5xx so we can return the structured report
        // even on apply failure (409 is normal when an apply aborts).
        'http_errors' => FALSE,
        'headers' => ['Accept' => 'application/json'],
      ]);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException(sprintf('Push to %s failed at transport level: %s', $url, $e->getMessage()), 0, $e);
    }

    $body = (string) $response->getBody();
    try {
      $report = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \RuntimeException(sprintf('Remote returned non-JSON body for %s: %s', $url, $e->getMessage()), 0, $e);
    }

    return [
      'http_status' => $response->getStatusCode(),
      'report' => is_array($report) ? $report : ['raw' => $report],
    ];
  }

}
