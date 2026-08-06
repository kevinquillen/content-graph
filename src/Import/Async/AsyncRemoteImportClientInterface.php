<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

/**
 * Outbound HTTP client for the async import endpoints.
 *
 * Counterpart to RemoteImportClientInterface but for the async
 * pipeline. The sync client returns a full apply report from the
 * remote because it blocks until apply finishes; the async client
 * returns a job ticket and the caller polls separately.
 */
interface AsyncRemoteImportClientInterface {

  /**
   * POSTs a package to the remote import-preview endpoint.
   *
   * Returns the planner result. Preview mode runs validation +
   * structural / content preflight + per-entity planning AGAINST the
   * target site, then discards the package. Nothing reaches the queue;
   * the dispatch log on the source side is unaffected; the target's
   * import_job table is untouched.
   *
   * Returned shape: ['package_uuid' => ..., 'validation' => [...],
   * 'preflight' => [...], 'counts_by_status' => [...],
   * 'can_apply' => bool, 'items' => [...]] — verbatim what the
   * remote's preview endpoint produced.
   *
   * @throws \RuntimeException
   *   When the transport call fails or the remote responds with a
   *   non-200 status.
   */
  public function previewAsync(
    string $packagePath,
    string $remoteBaseUrl,
    string $username,
    string $password,
    float $timeoutSeconds = 600.0,
  ): array;

  /**
   * Streams a package to the remote's /content-graph/import-async endpoint.
   *
   * Returns the job ticket from the 202: job_uuid + status_token +
   * status_url. The caller (typically a Drush command) caches the
   * token locally so subsequent status polls don't need basic auth.
   *
   * @param string $packagePath
   *   Absolute filesystem path to the package zip.
   * @param string $remoteBaseUrl
   *   Base URL of the remote, e.g. https://target.example.com.
   * @param string $username
   *   Basic-auth username on the remote.
   * @param string $password
   *   Basic-auth password on the remote.
   * @param string|null $requestId
   *   Optional idempotency key (1..128 printable ASCII).
   * @param bool $rollbackOnFailure
   *   Whether the remote should roll back on apply failure.
   * @param string|null $note
   *   Optional operator note attached to the job row.
   * @param float $timeoutSeconds
   *   Request timeout for the POST. Even for huge packages the POST
   *   itself is fast — the server returns 202 as soon as the upload
   *   lands; apply runs out-of-band.
   * @param string|null $operatorUuid
   *   UUID of the account that built the package, recorded on the remote's
   *   job row for audit. Never used for authorization: the remote
   *   authenticates the push itself and records that separately. Omitting
   *   it leaves the remote job with no operator, because the receiver reads
   *   this field from the request rather than from the package manifest.
   *
   * @return array{job_uuid: string, status_token: string, status_url: string, package_size: int, package_sha256: string, queued_at: int}
   *   The job ticket returned by the remote's 202 response.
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
    ?string $operatorUuid = NULL,
  ): array;

  /**
   * Polls the remote for a job's current status.
   *
   * No basic auth — the status_token gates this call. Returns the
   * full status payload as decoded JSON.
   *
   * @return array
   *   Shape depends on state: queued/processing carry progress;
   *   terminal carries report + (for failed) failure_kind.
   */
  public function getStatus(
    string $remoteBaseUrl,
    string $jobUuid,
    string $statusToken,
    float $timeoutSeconds = 30.0,
  ): array;

  /**
   * Cancels a queued job on the remote.
   *
   * Requires both basic auth (Drupal permission) and the status_token.
   *
   * @return array
   *   ['job_uuid' => uuid, 'status' => 'cancelled'] on success.
   */
  public function cancelJob(
    string $remoteBaseUrl,
    string $jobUuid,
    string $statusToken,
    string $username,
    string $password,
    float $timeoutSeconds = 30.0,
  ): array;

  /**
   * Asks the remote which packaged asset digests it already holds.
   *
   * Asset bytes dominate package size, so omitting the ones the target
   * already has is the largest available saving on a repeat push. Requires
   * basic auth: the answer discloses whether specific bytes exist there.
   *
   * @param string $remoteBaseUrl
   *   Base URL of the destination site.
   * @param list<array<string, mixed>> $assetRows
   *   The assets.json rows about to be packaged; only `uri` and `sha256`
   *   are sent.
   * @param string $username
   *   Basic auth username.
   * @param string $password
   *   Basic auth password.
   * @param float $timeoutSeconds
   *   Request timeout.
   *
   * @return list<string>
   *   The sha256 digests already present on the remote. An empty list is
   *   always a safe answer: it just means nothing gets omitted.
   */
  public function probeAssets(
    string $remoteBaseUrl,
    array $assetRows,
    string $username,
    string $password,
    float $timeoutSeconds = 30.0,
  ): array;

}
