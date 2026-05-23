<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Pushes a promotion package to a remote site's import endpoint.
 *
 * Outbound counterpart to the content_graph_remote receiver. Streams
 * the zip as a multipart upload so multi-GB packages do not load into
 * PHP memory. Returns the parsed ImportApplyReport from the remote.
 */
interface RemoteImportClientInterface {

  /**
   * Sends a package to the remote site.
   *
   * @param string $packagePath
   *   Absolute path to a package zip on the local filesystem.
   * @param string $remoteBaseUrl
   *   Base URL of the remote site (e.g. https://target.example.com).
   *   /content-graph/import is appended automatically.
   * @param string $username
   *   Basic-auth username on the remote.
   * @param string $password
   *   Basic-auth password on the remote.
   * @param bool $rollbackOnFailure
   *   Whether the remote should roll back partial applies.
   * @param float $timeoutSeconds
   *   Request timeout. Bulk packages on slow links may need much higher
   *   than the default 60 s.
   *
   * @return array{
   *   http_status: int,
   *   report: array,
   *   }
   *   The HTTP status and the decoded ImportApplyReport.
   *
   * @throws \RuntimeException
   *   On transport-level failure or malformed JSON in the response.
   */
  public function push(
    string $packagePath,
    string $remoteBaseUrl,
    string $username,
    string $password,
    bool $rollbackOnFailure = TRUE,
    float $timeoutSeconds = 600.0,
  ): array;

}
