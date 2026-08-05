<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

/**
 * Outcome of dispatching one package to one destination.
 *
 * Returned by StagingDispatcherInterface::dispatch(). Callers either
 * surface this back to the editor (job_uuid for status links) or
 * persist it via the dispatch log.
 */
final readonly class DispatchResult {

  /**
   * Constructs a DispatchResult.
   *
   * @param string $destinationId
   *   The StagingDestination machine name the package was sent to.
   * @param string $packageUuid
   *   UUID of the package the builder produced.
   * @param string|null $remoteJobUuid
   *   Job UUID returned by the remote, or NULL when the dispatch
   *   failed before/during the push (see $error).
   * @param list<string> $warnings
   *   Build-side warnings (from the package builder). Empty on
   *   clean builds.
   * @param string|null $error
   *   Human-readable error when the push failed. NULL on success.
   * @param int $bytesUploaded
   *   Size of the package file in bytes (for log + admin display).
   * @param string|null $statusToken
   *   Token returned by the remote for subsequent status / cancel
   *   calls. NULL on failure before the 202.
   * @param string|null $statusUrl
   *   Full status URL the remote echoed back. NULL on failure.
   * @param int $skippedCount
   *   Number of roots the builder skipped (missing fields, broken
   *   refs, unsupported types). Operators should be told when this
   *   is non-zero; the dispatch still went out but is partial.
   * @param int $trashChangeUpperBound
   *   Highest Trash outbox sequence carried by this dispatch.
   * @param int $trashChangeCount
   *   Number of pending Trash entity roots merged into the dispatch.
   */
  public function __construct(
    public string $destinationId,
    public string $packageUuid,
    public ?string $remoteJobUuid,
    public array $warnings = [],
    public ?string $error = NULL,
    public int $bytesUploaded = 0,
    public ?string $statusToken = NULL,
    public ?string $statusUrl = NULL,
    public int $skippedCount = 0,
    public int $trashChangeUpperBound = 0,
    public int $trashChangeCount = 0,
  ) {
  }

  /**
   * Whether the dispatch reached the remote and returned a job UUID.
   */
  public function isSuccess(): bool {
    return $this->error === NULL && $this->remoteJobUuid !== NULL;
  }

}
