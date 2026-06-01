<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\key\KeyRepositoryInterface;

/**
 * Default StagingDispatcher implementation.
 *
 * Flow:
 *   resolve destination (config)
 *   resolve key -> password
 *   build a package to a temp file (private:// scratch)
 *   POST it via the existing AsyncRemoteImportClient
 *   delete the temp file
 *   return DispatchResult
 *
 * Transport-level failures are captured into the returned
 * DispatchResult.error so the caller can persist the attempt to the
 * dispatch log; configuration errors (missing destination, missing
 * key) throw because they signal an operator setup problem rather
 * than a transient failure.
 *
 * Temp-file location is `temporary://content_graph_staging/outbound/`,
 * created lazily. The directory is operator-managed (sites/default/files
 * by default, or whatever `file_temp_path` setting points at). Files
 * are deleted in a finally so a transport crash mid-push doesn't leak
 * the package on disk. (Manifest is already in memory; the bytes-on-
 * disk window is only as long as the push.)
 */
final readonly class StagingDispatcher implements StagingDispatcherInterface {

  private const TEMP_DIR_URI = 'temporary://content_graph_staging/outbound';

  public function __construct(
    private ContentPackageBuilderInterface $builder,
    private AsyncRemoteImportClientInterface $remoteClient,
    private KeyRepositoryInterface $keyRepository,
    private FileSystemInterface $fileSystem,
    private AccountInterface $currentUser,
    private EntityTypeManagerInterface $entityTypeManager,
    private DispatchLogInterface $dispatchLog,
    private LoggerChannelInterface $logger,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function dispatch(
    array $roots,
    string $destinationId,
    ?string $note = NULL,
    ?string $operatorUuid = NULL,
  ): DispatchResult {
    $destination = StagingDestination::load($destinationId);
    if ($destination === NULL) {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" not found.', $destinationId));
    }
    if ($destination->getBaseUrl() === '' || $destination->getAuthUsername() === '' || $destination->getKeyId() === '') {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" is incomplete (base_url / auth_username / key_id required).', $destinationId));
    }

    $password = $this->resolveKeyValue($destination->getKeyId());
    if ($password === NULL || $password === '') {
      throw new \RuntimeException(sprintf('Key "%s" resolved to empty value — check Key module configuration.', $destination->getKeyId()));
    }

    $operatorUuid ??= $this->currentUserUuid();
    $packagePath = $this->reserveTempPath();
    $result = $this->runDispatch($destination, $roots, $password, $packagePath, $note, $operatorUuid);
    $this->dispatchLog->record($result, (int) $this->currentUser->id(), $roots, $note);
    return $result;
  }

  /**
   * Builds the package and posts it, returning a DispatchResult.
   *
   * Split out so dispatch() can wrap a single log write around the
   * outcome regardless of which code path produced it.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   */
  private function runDispatch(
    StagingDestination $destination,
    array $roots,
    string $password,
    string $packagePath,
    ?string $note,
    ?string $operatorUuid,
  ): DispatchResult {
    $destinationId = (string) $destination->id();
    try {
      $report = $this->builder->build($roots, $packagePath, $operatorUuid, []);
      $packageUuid = (string) ($report['package_uuid'] ?? '');
      $warnings = $report['warnings'] ?? [];
      $bytes = is_file($packagePath) ? (int) filesize($packagePath) : 0;
    }
    catch (\Throwable $e) {
      $this->safeUnlink($packagePath);
      $this->logger->error('Staging package build failed for destination %dest: %msg', [
        '%dest' => $destinationId,
        '%msg' => $e->getMessage(),
      ]);
      return new DispatchResult(
        destinationId: $destinationId,
        packageUuid: '',
        remoteJobUuid: NULL,
        warnings: [],
        error: 'Package build failed: ' . $e->getMessage(),
        bytesUploaded: 0,
      );
    }

    try {
      $response = $this->remoteClient->postAsync(
        packagePath: $packagePath,
        remoteBaseUrl: $destination->getBaseUrl(),
        username: $destination->getAuthUsername(),
        password: $password,
        requestId: $packageUuid !== '' ? $packageUuid : NULL,
        rollbackOnFailure: TRUE,
        note: $note,
        timeoutSeconds: (float) $destination->getTimeoutSeconds(),
      );
    }
    catch (\Throwable $e) {
      $this->logger->warning('Staging push failed to %dest (package %pkg): %msg', [
        '%dest' => $destinationId,
        '%pkg' => $packageUuid,
        '%msg' => $e->getMessage(),
      ]);
      return new DispatchResult(
        destinationId: $destinationId,
        packageUuid: $packageUuid,
        remoteJobUuid: NULL,
        warnings: $warnings,
        error: $e->getMessage(),
        bytesUploaded: $bytes,
      );
    }
    finally {
      $this->safeUnlink($packagePath);
    }

    $remoteJobUuid = (string) ($response['job_uuid'] ?? '');
    $statusToken = (string) ($response['status_token'] ?? '');
    $statusUrl = (string) ($response['status_url'] ?? '');
    return new DispatchResult(
      destinationId: $destinationId,
      packageUuid: $packageUuid,
      remoteJobUuid: $remoteJobUuid !== '' ? $remoteJobUuid : NULL,
      warnings: $warnings,
      error: NULL,
      bytesUploaded: $bytes,
      statusToken: $statusToken !== '' ? $statusToken : NULL,
      statusUrl: $statusUrl !== '' ? $statusUrl : NULL,
    );
  }

  /**
   * Resolves a Key module key id to its current value.
   *
   * Returns NULL when the key is missing or the backend can't produce
   * a value — the caller treats that as a configuration error.
   */
  private function resolveKeyValue(string $keyId): ?string {
    $key = $this->keyRepository->getKey($keyId);
    if ($key === NULL) {
      return NULL;
    }
    $value = $key->getKeyValue();
    return is_string($value) ? $value : NULL;
  }

  /**
   * Reserves a fresh path under the outbound temp dir.
   */
  private function reserveTempPath(): string {
    $dirUri = self::TEMP_DIR_URI;
    $this->fileSystem->prepareDirectory(
      $dirUri,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    );
    $filename = 'pkg_' . bin2hex(random_bytes(8)) . '.zip';
    $uri = $dirUri . '/' . $filename;
    return (string) $this->fileSystem->realpath($uri);
  }

  /**
   * Best-effort temp-file cleanup; logs at debug on failure.
   */
  private function safeUnlink(string $path): void {
    if ($path === '' || !is_file($path)) {
      return;
    }
    if (!@unlink($path)) {
      $this->logger->debug('Failed to delete staging temp file %path', ['%path' => $path]);
    }
  }

  /**
   * Returns the current user's UUID or NULL when anonymous.
   */
  private function currentUserUuid(): ?string {
    $id = (int) $this->currentUser->id();
    if ($id <= 0) {
      return NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($id);
    return $user !== NULL ? (string) $user->uuid() : NULL;
  }

}
