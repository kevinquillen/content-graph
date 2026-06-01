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

  private ?array $nextResponse = NULL;

  private ?\Throwable $nextException = NULL;

  private ?array $nextPreviewResponse = NULL;

  private ?\Throwable $nextPreviewException = NULL;

  public function setNextPreviewResponse(array $response): void {
    $this->nextPreviewResponse = $response;
    $this->nextPreviewException = NULL;
  }

  public function setNextPreviewException(\Throwable $e): void {
    $this->nextPreviewException = $e;
    $this->nextPreviewResponse = NULL;
  }

  public function setNextResponse(array $response): void {
    $this->nextResponse = $response;
    $this->nextException = NULL;
  }

  public function setNextException(\Throwable $e): void {
    $this->nextException = $e;
    $this->nextResponse = NULL;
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
   * {@inheritdoc}
   */
  public function cancelJob(string $remoteBaseUrl, string $jobUuid, string $statusToken, string $username, string $password, float $timeoutSeconds = 30.0): array {
    return [];
  }

}
