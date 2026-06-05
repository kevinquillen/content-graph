<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Dispatch;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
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
 *   return DispatchResult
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
    if ($roots === []) {
      // A zero-root dispatch builds an empty package and pushes it,
      // which is nonsensical and almost always a bug at the caller
      // (empty selection in a form, drush --uuid= with no value, etc.).
      // Refuse loudly so the bug surfaces immediately rather than
      // ending up as an empty 'sent' row in the dispatch log.
      throw new \InvalidArgumentException('At least one root is required for dispatch.');
    }
    $destination = StagingDestination::load($destinationId);
    if ($destination === NULL) {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" not found.', $destinationId));
    }
    if ($destination->getBaseUrl() === '' || $destination->getAuthUsername() === '' || $destination->getKeyId() === '') {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" is incomplete (base_url / auth_username / key_id required).', $destinationId));
    }

    // Transport policy: HTTPS by default; HTTP only for local-dev
    // hosts with insecure_allowed=TRUE. The form enforces this on
    // save, but we run the same check here so a config imported via
    // `drush config:import` or hand-edited YAML can't smuggle an
    // insecure destination into production. Refuses BEFORE
    // resolving the key (which would expose Key-module behavior to
    // an attacker probing destinations).
    $transportViolation = TransportPolicy::violation(
      $destination->getBaseUrl(),
      $destination->isInsecureAllowed(),
    );
    if ($transportViolation !== NULL) {
      throw new \InvalidArgumentException(sprintf(
        'Dispatch denied for destination "%s": %s',
        $destinationId,
        $transportViolation,
      ));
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

    // Loud-log every dispatch to a permissive-transport destination
    // so operators notice the persistent presence of the config in
    // the log feed. Goes to dblog at warning level.
    //
    // The flag only relaxes the scheme gate (plaintext `http://` to
    // local-dev hosts); TLS verification stays strict. The previous
    // log copy claimed "traffic may travel without TLS verification"
    // — that was misleading because the HTTP client never disables
    // verify. Wording corrected after the 2026-06-05 Codex re-review.
    if ($destination->isInsecureAllowed()) {
      $this->logger->warning(
        'Permissive transport: destination %dest is configured with insecure_allowed=TRUE. Plaintext http:// is accepted for local-dev hosts on this destination.',
        ['%dest' => $destinationId],
      );
    }

    $password = $this->resolveKeyValue($destination->getKeyId());
    if ($password === NULL || $password === '') {
      throw new \RuntimeException(sprintf('Key "%s" resolved to empty value — check Key module configuration.', $destination->getKeyId()));
    }

    // Verify the current user has view-access to each declared root.
    // The package builder doesn't check — it can't, since it's also
    // used by the indexer/rebuilder which legitimately walk everything
    // as a system task. The access gate belongs on the dispatch path,
    // because that's where the operator's identity matters.
    $this->assertRootAccess($roots);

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
    if ($roots === []) {
      throw new \InvalidArgumentException('At least one root is required for preview.');
    }
    $destination = StagingDestination::load($destinationId);
    if ($destination === NULL) {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" not found.', $destinationId));
    }
    if ($destination->getBaseUrl() === '' || $destination->getAuthUsername() === '' || $destination->getKeyId() === '') {
      throw new \InvalidArgumentException(sprintf('StagingDestination "%s" is incomplete.', $destinationId));
    }
    // Same transport policy as dispatch() — preview makes the same
    // outbound HTTP call and would leak the same Basic Auth creds on
    // plaintext.
    $transportViolation = TransportPolicy::violation(
      $destination->getBaseUrl(),
      $destination->isInsecureAllowed(),
    );
    if ($transportViolation !== NULL) {
      throw new \InvalidArgumentException(sprintf(
        'Preview denied for destination "%s": %s',
        $destinationId,
        $transportViolation,
      ));
    }
    if ($destination->isProtected() && !$this->currentUser->hasPermission('dispatch to protected destinations')) {
      throw new \InvalidArgumentException(sprintf(
        'Preview denied: destination "%s" is protected.',
        $destinationId,
      ));
    }
    $password = $this->resolveKeyValue($destination->getKeyId());
    if ($password === NULL || $password === '') {
      throw new \RuntimeException(sprintf('Key "%s" resolved empty.', $destination->getKeyId()));
    }
    $this->assertRootAccess($roots);

    $operatorUuid ??= $this->currentUserUuid();
    $packagePath = $this->reserveTempPath();
    try {
      $this->builder->build($roots, $packagePath, $operatorUuid, []);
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
      $this->logger->error('Staging package build failed for destination %dest: %msg', [
        '%dest' => $destinationId,
        '%msg' => $this->scrubMessage($e->getMessage()),
      ]);
      return new DispatchResult(
        destinationId: $destinationId,
        packageUuid: '',
        remoteJobUuid: NULL,
        warnings: [],
        error: 'Package build failed: ' . $this->scrubMessage($e->getMessage()),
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
   * One-line description of the first few skipped entries for the log.
   *
   * @param list<array{entity_type: string, uuid: string, reason: string}> $skipped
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
   */
  private function assertRootAccess(array $roots): void {
    foreach ($roots as $root) {
      $entityType = (string) ($root['entity_type'] ?? '');
      $uuid = (string) ($root['uuid'] ?? '');
      if ($entityType === '' || $uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
        throw new \InvalidArgumentException(sprintf('Invalid root: entity_type="%s" uuid="%s".', $entityType, $uuid));
      }
      $matches = $this->entityTypeManager->getStorage($entityType)->loadByProperties(['uuid' => $uuid]);
      $entity = $matches !== [] ? reset($matches) : NULL;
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
   * Removes URL-embedded basic-auth credentials from a log/error
   * message before persisting or logging.
   *
   * Guzzle and PHP error messages occasionally include the full
   * request URL in their text, which for basic-auth pushes can be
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
