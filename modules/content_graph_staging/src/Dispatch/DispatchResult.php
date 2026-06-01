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
   */
  public function __construct(
    public string $destinationId,
    public string $packageUuid,
    public ?string $remoteJobUuid,
    public array $warnings = [],
    public ?string $error = NULL,
    public int $bytesUploaded = 0,
  ) {
  }

  public function isSuccess(): bool {
    return $this->error === NULL && $this->remoteJobUuid !== NULL;
  }

}
