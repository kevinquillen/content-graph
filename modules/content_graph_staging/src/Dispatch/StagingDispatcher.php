<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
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
 *   return DispatchResult.
 *
 * Transport-level failures are captured into the returned
 * DispatchResult.error so the caller can persist the attempt to the
 * dispatch log; configuration errors (missing destination, missing
 * key) throw because they signal an operator setup problem rather
 * than a transient failure.
 *
 * Package storage is `private://content_graph_staging/outbound/`,
 * created lazily. We DELIBERATELY refuse to fall back to
 * temporary:// when private files aren't configured: a package
 * payload is the full content closure (drafts, PII, anything the
 * editor could see), and the public files dir is at best behind a
 * .htaccess deny and at worst directly web-reachable. Private
 * files is the standard Drupal answer for "secrets at rest" — we
 * require it.
 *
 * Files are deleted in a finally so a transport crash mid-push
 * doesn't leak the package on disk. Stragglers are mopped up by
 * StagingRetentionService on cron — see that service's docblock
 * for the threshold.
 */
final readonly class StagingDispatcher implements StagingDispatcherInterface {

  public const OUTBOUND_DIR_URI = 'private://content_graph_staging/outbound';

  /**
   * What an operator is told when the package build fails.
   */
  private const BUILD_FAILED_MESSAGE = 'Package build failed. The details have been logged.';

  public function __construct(
    private ContentPackageBuilderInterface $builder,
    private AsyncRemoteImportClientInterface $remoteClient,
    private KeyRepositoryInterface $keyRepository,
    private FileSystemInterface $fileSystem,
    private AccountInterface $currentUser,
    private EntityTypeManagerInterface $entityTypeManager,
    private DispatchLogInterface $dispatchLog,
    private ConfigFactoryInterface $configFactory,
    private LoggerChannelInterface $logger,
    private TrashAwareLoader $trashAwareLoader,
    private PackageAccessChecker $packageAccess,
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

    // Protected destinations require the additional permission. We
    // check BEFORE resolving the key so an unauthorized caller can't
    // probe for which destinations have which keys configured by
    // watching error message shapes.
    if ($destination->isProtected() && !$this->currentUser->hasPermission('dispatch to protected destinations')) {
      throw new \InvalidArgumentException(sprintf(
        'Dispatch denied: destination "%s" is protected; the "dispatch to protected destinations" permission is required.',
        $destinationId,
      ));
    }

    $roots = $this->normalizeRoots($roots);
    if ($roots === []) {
      throw new \InvalidArgumentException('At least one root is required for dispatch.');
    }

    // Loud-log every dispatch to an insecure destination so operators
    // notice the persistent presence of an insecure config in the
    // log feed. Goes to dblog at warning level.
    if ($destination->isInsecureAllowed()) {
      $this->logger->warning(
        'Insecure dispatch: destination %dest is configured with insecure_allowed=TRUE. Traffic may travel without TLS verification.',
        ['%dest' => $destinationId],
      );
    }

    $password = $this->resolveKeyValue($destination->getKeyId());
    if ($password === NULL || $password === '') {
      throw new \RuntimeException(sprintf('Key "%s" resolved to empty value — check Key module configuration.', $destination->getKeyId()));
    }

    // Verify the current user can view each declared root, then all of
    // what the package will carry. The package builder doesn't check — it
    // can't, since it's also used by the indexer/rebuilder which
    // legitimately walk everything as a system task. The access gate
    // belongs on the dispatch path, because that's where the operator's
    // identity matters.
    $this->assertRootAccess($roots);
    $this->packageAccess->assertCanPackage($roots, $this->currentUser);

    $operatorUuid ??= $this->currentUserUuid();
    $packagePath = $this->reserveTempPath();
    $result = $this->runDispatch($destination, $roots, $password, $packagePath, $note, $operatorUuid);
    $this->dispatchLog->record($result, (int) $this->currentUser->id(), $roots, $note);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function preview(
    array $roots,
    string $destinationId,
    ?string $operatorUuid = NULL,
  ): array {
    $destination = StagingDestination::load($destinationId);
    if ($destination === NULL) {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" not found.', $destinationId));
    }
    if ($destination->getBaseUrl() === '' || $destination->getAuthUsername() === '' || $destination->getKeyId() === '') {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" is incomplete.', $destinationId));
    }
    if ($destination->isProtected() && !$this->currentUser->hasPermission('dispatch to protected destinations')) {
      throw new \InvalidArgumentException(sprintf(
        'Preview denied: destination "%s" is protected.',
        $destinationId,
      ));
    }
    $roots = $this->normalizeRoots($roots);
    if ($roots === []) {
      throw new \InvalidArgumentException('At least one root is required for preview.');
    }
    $password = $this->resolveKeyValue($destination->getKeyId());
    if ($password === NULL || $password === '') {
      throw new \RuntimeException(sprintf('Key "%s" resolved empty.', $destination->getKeyId()));
    }
    $this->assertRootAccess($roots);
    $this->packageAccess->assertCanPackage($roots, $this->currentUser);

    $operatorUuid ??= $this->currentUserUuid();
    $packagePath = $this->reserveTempPath();
    try {
      try {
        $this->builder->build($roots, $packagePath, $operatorUuid, []);
      }
      catch (\Throwable $e) {
        $this->logBuildFailure($destinationId, $e);
        throw new \RuntimeException(self::BUILD_FAILED_MESSAGE);
      }
      $bytes = is_file($packagePath) ? (int) filesize($packagePath) : 0;
      $maxBytes = $this->maxPackageBytes();
      if ($maxBytes > 0 && $bytes > $maxBytes) {
        throw new \RuntimeException(sprintf(
          'Package size %d bytes exceeds configured max_package_bytes %d.',
          $bytes,
          $maxBytes,
        ));
      }
      return $this->remoteClient->previewAsync(
        packagePath: $packagePath,
        remoteBaseUrl: $destination->getBaseUrl(),
        username: $destination->getAuthUsername(),
        password: $password,
        timeoutSeconds: (float) $destination->getTimeoutSeconds(),
      );
    }
    finally {
      $this->safeUnlink($packagePath);
    }
  }

  /**
   * Builds the package and posts it, returning a DispatchResult.
   *
   * Split out so dispatch() can wrap a single log write around the
   * outcome regardless of which code path produced it.
   *
   * @param \Drupal\content_graph_staging\Entity\StagingDestination $destination
   *   The destination the package is pushed to.
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The root entities to serialize into the package.
   * @param string $password
   *   The resolved secret used for HTTP basic auth against the remote.
   * @param string $packagePath
   *   Absolute path to the scratch file the package is written to.
   * @param string|null $note
   *   Optional operator note forwarded to the remote import job.
   * @param string|null $operatorUuid
   *   UUID of the operator account recorded on the package.
   *
   * @return \Drupal\content_graph_staging\Dispatch\DispatchResult
   *   The outcome of the build-and-push.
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
      $report = $this->builder->build($roots, $packagePath, $operatorUuid, [
        'asset_probe' => $this->assetProbeFor($destination, $password),
      ]);
      $packageUuid = (string) ($report['package_uuid'] ?? '');
      $warnings = is_array($report['warnings'] ?? NULL) ? $report['warnings'] : [];
      $skipped = is_array($report['skipped'] ?? NULL) ? $report['skipped'] : [];
      $bytes = is_file($packagePath) ? (int) filesize($packagePath) : 0;
      // Visibility: when the builder skipped roots or emitted
      // warnings, the dispatch still proceeds (a partial package is
      // often the operator's intent — "ship what you can"), but log
      // both so the issue surfaces in dblog rather than disappearing.
      if ($skipped !== []) {
        $this->logger->warning('Build for %dest skipped %count root(s): %list', [
          '%dest' => $destinationId,
          '%count' => count($skipped),
          '%list' => $this->summarizeSkipped($skipped),
        ]);
      }
      foreach ($warnings as $w) {
        $this->logger->notice('Build warning for %dest: %msg', [
          '%dest' => $destinationId,
          '%msg' => is_string($w) ? $w : json_encode($w),
        ]);
      }
    }
    catch (\Throwable $e) {
      $this->safeUnlink($packagePath);
      $this->logBuildFailure($destinationId, $e);
      return new DispatchResult(
        destinationId: $destinationId,
        packageUuid: '',
        remoteJobUuid: NULL,
        warnings: [],
        error: self::BUILD_FAILED_MESSAGE,
        bytesUploaded: 0,
      );
    }

    // Refuse oversized packages before the push so we don't pay the
    // upload cost only to time out — protects target disk too.
    $maxBytes = $this->maxPackageBytes();
    if ($maxBytes > 0 && $bytes > $maxBytes) {
      $this->safeUnlink($packagePath);
      $this->logger->warning('Staging package %pkg exceeds max_package_bytes (%bytes > %max)', [
        '%pkg' => $packageUuid,
        '%bytes' => $bytes,
        '%max' => $maxBytes,
      ]);
      return new DispatchResult(
        destinationId: $destinationId,
        packageUuid: $packageUuid,
        remoteJobUuid: NULL,
        warnings: $warnings,
        error: sprintf('Package size %d bytes exceeds configured max_package_bytes %d. Reduce the selection or raise the cap.', $bytes, $maxBytes),
        bytesUploaded: $bytes,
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
        operatorUuid: $operatorUuid,
      );
    }
    catch (\Throwable $e) {
      $scrubbed = $this->scrubMessage($e->getMessage());
      $this->logger->warning('Staging push failed to %dest (package %pkg): %msg', [
        '%dest' => $destinationId,
        '%pkg' => $packageUuid,
        '%msg' => $scrubbed,
      ]);
      return new DispatchResult(
        destinationId: $destinationId,
        packageUuid: $packageUuid,
        remoteJobUuid: NULL,
        warnings: $warnings,
        error: $scrubbed,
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
      skippedCount: count($skipped),
    );
  }

  /**
   * Merges a destination's pending Trash roots without duplicates.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   Deduplicated, well-formed roots.
   */
  private function normalizeRoots(array $roots): array {
    $merged = [];
    foreach ($roots as $root) {
      if (empty($root['entity_type']) || empty($root['uuid'])) {
        continue;
      }
      $key = $root['entity_type'] . ':' . $root['uuid'];
      $merged[$key] = [
        'entity_type' => (string) $root['entity_type'],
        'uuid' => (string) $root['uuid'],
      ];
    }
    return array_values($merged);
  }

  /**
   * One-line description of the first few skipped entries for the log.
   *
   * @param list<array{entity_type: string, uuid: string, reason: string}> $skipped
   *   The skipped-root records emitted by the package builder.
   */
  private function summarizeSkipped(array $skipped): string {
    $first = array_slice($skipped, 0, 5);
    $parts = array_map(
      static fn (array $s) => sprintf(
        '%s/%s (%s)',
        $s['entity_type'] ?? '?',
        $s['uuid'] ?? '?',
        $s['reason'] ?? 'unknown',
      ),
      $first,
    );
    $tail = count($skipped) > 5 ? sprintf(' +%d more', count($skipped) - 5) : '';
    return implode(', ', $parts) . $tail;
  }

  /**
   * Builds the asset-negotiation callback handed to the package builder.
   *
   * Asks the destination which asset digests it already holds so their
   * bytes can be left out of the zip. Asset bytes are the bulk of a
   * package, so this is the difference between shipping megabytes and
   * kilobytes on a repeat push.
   *
   * A failure here is deliberately non-fatal. The builder swallows what
   * this throws and omits nothing, which produces a larger package rather
   * than a failed dispatch. An older destination without the probe
   * endpoint therefore keeps working unchanged.
   *
   * @param \Drupal\content_graph_staging\Entity\StagingDestination $destination
   *   The destination being dispatched to.
   * @param string $password
   *   The resolved basic auth password for that destination.
   *
   * @return callable(list<array<string, mixed>>): list<string>
   *   Callable taking assets.json rows and returning digests to omit.
   */
  private function assetProbeFor(StagingDestination $destination, string $password): callable {
    return function (array $rows) use ($destination, $password): array {
      $known = $this->remoteClient->probeAssets(
        $destination->getBaseUrl(),
        $rows,
        $destination->getAuthUsername(),
        $password,
      );
      if ($known !== []) {
        $this->logger->info('Destination %dest already holds %count of %total asset(s); omitting their bytes.', [
          '%dest' => (string) $destination->id(),
          '%count' => count($known),
          '%total' => count($rows),
        ]);
      }
      return $known;
    };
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
    $dirUri = self::OUTBOUND_DIR_URI;
    if (!$this->fileSystem->prepareDirectory(
      $dirUri,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      // private:// resolves to NULL when file_private_path is unset;
      // prepareDirectory then returns FALSE. Refuse rather than
      // silently fall back to a web-reachable scheme.
      throw new \RuntimeException(
        'private:// is not configured on this site; cannot stage outbound packages. '
        . 'Set $settings[\'file_private_path\'] in settings.php (Drupal docs: '
        . 'https://www.drupal.org/documentation/modules/file).',
      );
    }
    $filename = 'pkg_' . bin2hex(random_bytes(8)) . '.zip';
    $uri = $dirUri . '/' . $filename;
    $realpath = $this->fileSystem->realpath($uri);
    if (!is_string($realpath) || $realpath === '') {
      throw new \RuntimeException(sprintf(
        'Failed to resolve outbound package path for %s — private:// stream wrapper misconfigured.',
        $uri,
      ));
    }
    return $realpath;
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

  /**
   * Verifies the current user has view-access to every declared root.
   *
   * Throws \InvalidArgumentException on the first failure — refuses
   * to dispatch partial selections. The check loads each root via
   * UUID; missing entities surface as a separate error (the closure
   * walker would also surface them, but failing fast here is clearer).
   *
   * Drush invocations: when running under uid 1 (`drush --user=1`),
   * Drupal's access system grants everything, so this passes silently.
   * When running as an unprivileged user, the check fires the same as
   * the web UI.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The root entities the current user must have view-access to.
   */
  private function assertRootAccess(array $roots): void {
    foreach ($roots as $root) {
      $entityType = (string) ($root['entity_type'] ?? '');
      $uuid = (string) ($root['uuid'] ?? '');
      if ($entityType === '' || $uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
        throw new \InvalidArgumentException(sprintf('Invalid root: entity_type="%s" uuid="%s".', $entityType, $uuid));
      }
      // Trash-aware, because a deletion is dispatched from the trash
      // listing and Trash's storage handler hides those rows from an
      // ordinary load. Without this every promoted deletion failed here
      // with "Root not found" for content the operator had just selected.
      $entity = $this->trashAwareLoader->loadByUuid($entityType, $uuid);
      if (!$entity instanceof EntityInterface) {
        throw new \InvalidArgumentException(sprintf('Root not found: %s/%s.', $entityType, $uuid));
      }
      if (!$entity->access('view', $this->currentUser)) {
        // Surface in a way that's diagnostic for the operator but
        // doesn't leak which UUID belongs to a hidden entity — we
        // only got here because they passed it in, so they already
        // know it exists.
        throw new \InvalidArgumentException(sprintf(
          'Access denied: current user lacks view-access to %s/%s.',
          $entityType,
          $uuid,
        ));
      }
    }
  }

  /**
   * Logs why a package build failed, for the site log only.
   *
   * Builder errors carry absolute filesystem paths, so operators are
   * shown BUILD_FAILED_MESSAGE and the detail stays here.
   */
  private function logBuildFailure(string $destinationId, \Throwable $e): void {
    $this->logger->error('Staging package build failed for destination %dest: %msg', [
      '%dest' => $destinationId,
      '%msg' => $this->scrubMessage($e->getMessage()),
    ]);
  }

  /**
   * Removes URL-embedded basic-auth credentials from a message.
   *
   * Runs before persisting or logging. Guzzle and PHP error messages
   * occasionally include the full request URL in their text, which for
   * basic-auth pushes can be
   * `https://user:password@host/path`. The regex catches the
   * userinfo segment in any scheme://user:pass@host form and
   * replaces it with `:REDACTED@`.
   */
  private function scrubMessage(string $message): string {
    return (string) preg_replace(
      '#(?<scheme>https?|ftp)://[^/@\s:]+:([^/@\s]+)@#i',
      '${scheme}://REDACTED:REDACTED@',
      $message,
    );
  }

  /**
   * Returns the configured max package size in bytes, or 0 for no cap.
   */
  private function maxPackageBytes(): int {
    return max(0, (int) $this->configFactory
      ->get('content_graph_staging.settings')
      ->get('max_package_bytes') ?? 0);
  }

}
