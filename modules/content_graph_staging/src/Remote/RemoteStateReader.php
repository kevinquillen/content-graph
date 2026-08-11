<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Remote;

use Drupal\Core\Session\AccountInterface;
use Drupal\content_graph_staging\StagingDestinationInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads one entity's state from a configured destination.
 *
 * The inverse direction to StagingDispatcher: same destinations, same
 * credentials, same trust boundary, but reading instead of pushing.
 * ADR 0003 anticipated this as "a 'pulls via API token' model could be
 * added as a parallel mode" and deferred it; this is the read half of
 * that, without the write half.
 *
 * Nothing new is needed on the remote. content_graph_api's relations
 * endpoint already returns the projection row for a uuid, already
 * applies per-entity and per-field access, and already answers 404 for
 * content the caller may not see. This wants the row, not the edges.
 *
 * Authorization runs before the key is resolved, matching the
 * dispatcher's posture (ADR 0003 §2): an operator who may not use a
 * destination should never cause its secret to be read out of Key.
 */
final class RemoteStateReader implements RemoteStateReaderInterface {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly KeyRepositoryInterface $keyRepository,
    private readonly AccountInterface $currentUser,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Fetches a destination's projection row for one entity.
   *
   * @param \Drupal\content_graph_staging\StagingDestinationInterface $destination
   *   The destination to read from.
   * @param string $entityType
   *   The entity type ID.
   * @param string $uuid
   *   The uuid, which is the identity both sides agree on.
   *
   * @return array{status: string, row?: array<string, mixed>, message?: string}
   *   `status` is one of ok, absent, denied, forbidden, misconfigured,
   *   error. Only `ok` carries a row.
   */
  public function fetch(StagingDestinationInterface $destination, string $entityType, string $uuid): array {
    // Before the key, always. Reading a protected environment is at
    // least as sensitive as writing to one: it discloses content that
    // may be embargoed here.
    if ($destination->isProtected() && !$this->currentUser->hasPermission('dispatch to protected destinations')) {
      return [
        'status' => 'forbidden',
        'message' => 'This destination is protected and you lack the required permission.',
      ];
    }

    $baseUrl = rtrim($destination->getBaseUrl(), '/');
    $username = $destination->getAuthUsername();
    $secret = $this->resolveKeyValue($destination->getKeyId());

    if ($baseUrl === '' || $username === '' || $secret === NULL) {
      return [
        'status' => 'misconfigured',
        'message' => 'This destination is missing a URL, username or key.',
      ];
    }

    $url = sprintf(
      '%s/api/content-graph/entity/%s/%s/relations',
      $baseUrl,
      rawurlencode($entityType),
      rawurlencode($uuid),
    );

    try {
      $response = $this->httpClient->request('GET', $url, [
        'auth' => [$username, $secret],
        'timeout' => $destination->getTimeoutSeconds(),
        'connect_timeout' => $destination->getTimeoutSeconds(),
        'headers' => ['Accept' => 'application/json'],
        // A comparison that accepts a forged certificate is worse than
        // no comparison: it would report another host's content as this
        // environment's.
        'verify' => TRUE,
        'http_errors' => FALSE,
      ]);
    }
    catch (GuzzleException $exception) {
      // Never the URL: ADR 0003 §7 records basic-auth credentials
      // turning up in message text via request URLs.
      $this->logger->warning('Remote compare against "@id" failed: @class', [
        '@id' => $destination->id(),
        '@class' => get_class($exception),
      ]);
      return ['status' => 'error', 'message' => 'The destination could not be reached.'];
    }

    return match ($response->getStatusCode()) {
      // 404 covers both "no such entity" and "you may not see it".
      // Collapsing them is the endpoint's deliberate refusal to
      // disclose which, and this must not try to tell them apart.
      Response::HTTP_NOT_FOUND => ['status' => 'absent'],
      Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN => [
        'status' => 'denied',
        'message' => 'The destination rejected the configured credentials.',
      ],
      Response::HTTP_OK => $this->decodeRow($response->getBody()->getContents()),
      default => [
        'status' => 'error',
        'message' => sprintf('The destination answered %d.', $response->getStatusCode()),
      ],
    };
  }

  /**
   * Extracts the entity row from a successful response body.
   *
   * @return array{status: string, row?: array<string, mixed>, message?: string}
   *   An ok result carrying the row, or an error.
   */
  private function decodeRow(string $body): array {
    $decoded = json_decode($body, TRUE);
    $row = is_array($decoded) ? ($decoded['entity'] ?? NULL) : NULL;

    return is_array($row)
      ? ['status' => 'ok', 'row' => $row]
      : ['status' => 'error', 'message' => 'The destination returned an unreadable response.'];
  }

  /**
   * Resolves a Key reference to its secret.
   *
   * NULL when the key is missing or its backend cannot produce a value,
   * which the caller reports as a configuration error rather than as a
   * failed comparison.
   */
  private function resolveKeyValue(string $keyId): ?string {
    if ($keyId === '') {
      return NULL;
    }

    $key = $this->keyRepository->getKey($keyId);

    if ($key === NULL) {
      return NULL;
    }

    $value = $key->getKeyValue();

    return is_string($value) && $value !== '' ? $value : NULL;
  }

}
