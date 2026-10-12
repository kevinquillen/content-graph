<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;

/**
 * Test stub for the async remote client.
 *
 * Each test arms the stub with either a canned response or an
 * exception to throw; subsequent calls consume the armed value once,
 * then throw a "stub exhausted" error so a missing arm is loud.
 */
final class StubAsyncRemoteImportClient implements AsyncRemoteImportClientInterface {

  /**
   * The response returned by the next postAsync() call.
   *
   * @var array<string, mixed>|null
   */
  private ?array $nextResponse = NULL;

  /**
   * The exception thrown by the next postAsync() call.
   *
   * @var \Throwable|null
   */
  private ?\Throwable $nextException = NULL;

  /**
   * The response returned by the next previewAsync() call.
   *
   * @var array<string, mixed>|null
   */
  private ?array $nextPreviewResponse = NULL;

  /**
   * The exception thrown by the next previewAsync() call.
   *
   * @var \Throwable|null
   */
  private ?\Throwable $nextPreviewException = NULL;

  /**
   * Arms the response returned by the next previewAsync() call.
   *
   * @param array<string, mixed> $response
   *   The preview response to return.
   */
  public function setNextPreviewResponse(array $response): void {
    $this->nextPreviewResponse = $response;
    $this->nextPreviewException = NULL;
  }

  /**
   * Arms the exception thrown by the next previewAsync() call.
   *
   * @param \Throwable $e
   *   The exception to throw.
   */
  public function setNextPreviewException(\Throwable $e): void {
    $this->nextPreviewException = $e;
    $this->nextPreviewResponse = NULL;
  }

  /**
   * Arms the response returned by the next postAsync() call.
   *
   * @param array<string, mixed> $response
   *   The response to return.
   */
  public function setNextResponse(array $response): void {
    $this->nextResponse = $response;
    $this->nextException = NULL;
  }

  /**
   * Arms the exception thrown by the next postAsync() call.
   *
   * @param \Throwable $e
   *   The exception to throw.
   */
  public function setNextException(\Throwable $e): void {
    $this->nextException = $e;
    $this->nextResponse = NULL;
  }

  /**
   * The operator uuid the last push carried, for assertion.
   *
   * Captured because the receiver reads operator_uuid from the request
   * rather than from the package manifest, so a client that does not send
   * it leaves every remote job row without an operator — silently, and
   * only visibly on the far side.
   */
  public ?string $lastOperatorUuid = NULL;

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
    ?string $operatorUuid = NULL,
  ): array {
    $this->lastOperatorUuid = $operatorUuid;
    if ($this->nextException !== NULL) {
      $e = $this->nextException;
      $this->nextException = NULL;
      throw $e;
    }
    if ($this->nextResponse === NULL) {
      throw new \LogicException('StubAsyncRemoteImportClient: no response armed.');
    }
    $response = $this->nextResponse;
    $this->nextResponse = NULL;
    return $response;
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
    if ($this->nextPreviewException !== NULL) {
      $e = $this->nextPreviewException;
      $this->nextPreviewException = NULL;
      throw $e;
    }
    if ($this->nextPreviewResponse === NULL) {
      throw new \LogicException('StubAsyncRemoteImportClient: no preview response armed.');
    }
    $response = $this->nextPreviewResponse;
    $this->nextPreviewResponse = NULL;
    return $response;
  }

  /**
   * {@inheritdoc}
   */
  public function getStatus(string $remoteBaseUrl, string $jobUuid, string $statusToken, float $timeoutSeconds = 30.0): array {
    return [];
  }

  /**
   * Job UUIDs cancelJob() was asked to cancel, in call order.
   *
   * @var list<string>
   */
  public array $cancelledJobs = [];

  /**
   * {@inheritdoc}
   */
  public function cancelJob(string $remoteBaseUrl, string $jobUuid, string $statusToken, string $username, string $password, float $timeoutSeconds = 30.0): array {
    $this->cancelledJobs[] = $jobUuid;
    return ['status' => 'cancelled'];
  }

  /**
   * Digests the stub reports the remote as already holding.
   *
   * @var list<string>
   */
  public array $knownAssetHashes = [];

  /**
   * The asset rows the dispatcher last probed with.
   *
   * @var list<array<string, mixed>>
   */
  public array $probedAssetRows = [];

  /**
   * {@inheritdoc}
   */
  public function probeAssets(string $remoteBaseUrl, array $assetRows, string $username, string $password, float $timeoutSeconds = 30.0): array {
    $this->probedAssetRows = $assetRows;
    return $this->knownAssetHashes;
  }

}
