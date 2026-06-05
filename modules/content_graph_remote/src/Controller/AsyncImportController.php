<?php

declare(strict_types=1);

namespace Drupal\content_graph_remote\Controller;

use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobDispatcherInterface;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Async import HTTP endpoints — POST receive, GET status, DELETE cancel.
 *
 * Endpoint contract per .plan/content-graph-async-import.md and the
 * security commitments in docs/decisions/0002-async-pipeline-security-
 * posture.md.
 *
 * POST /content-graph/import-async
 *   multipart/form-data:
 *     package              file       The zip
 *     package_sha256       string     64-hex; server recomputes and rejects on mismatch
 *     request_timestamp    int        Unix epoch seconds; rejected if outside +-replay_window_seconds
 *     request_id           string     Optional 1..128 ascii; idempotency key
 *     rollback_on_failure  "1"|"0"    Optional, default "1"
 *     operator_uuid        string     Optional; audit-only, NOT auth
 *     note                 string     Optional, <=512 chars
 *   200 → on dedup hit (returning existing job_uuid)
 *   202 → queued
 *   400/422 → validation rejections
 *   413 → oversize (also rejected by webserver before we see it)
 *   503 → private:// not writable
 *
 * GET /content-graph/import-job/{job_uuid}
 *   X-Content-Graph-Status-Token: <token>
 *   200 → status payload (state-shaped JSON)
 *   403 → token mismatch (constant-time compared)
 *   404 → unknown job_uuid
 *   410 → purged after retention
 *
 * DELETE /content-graph/import-job/{job_uuid}
 *   X-Content-Graph-Status-Token: <token>
 *   200 → cancelled
 *   409 → not in queued state (already processing or terminal)
 *   403 / 404 → as above
 */
final class AsyncImportController implements ContainerInjectionInterface {

  /**
   * Where parked zips live until the worker consumes them.
   */
  private const PACKAGE_DIRECTORY = 'private://content-graph/jobs';

  /**
   * Replay window (seconds) for the request_timestamp gate.
   *
   * Captured POSTs outside this window are rejected as
   * `replay_window_exceeded` even if their other fields validate.
   * Config-overridable once Phase 4's config object lands; default
   * is 10 minutes which tolerates normal clock skew between source
   * and target hosts.
   */
  private const REPLAY_WINDOW_SECONDS = 600;

  /**
   * Hard cap on the request_id length to avoid pathological inputs.
   */
  private const REQUEST_ID_MAX_LENGTH = 128;

  /**
   * Hard cap on the note length matching the staging-side DB column.
   */
  private const NOTE_MAX_LENGTH = 512;

  /**
   * Canonical UUID v1-v5 hex pattern with hyphens (`8-4-4-4-12`).
   *
   * `operator_uuid` is audit-only — it isn't used for authentication —
   * but the value reaches admin render paths (the import-jobs list).
   * Drupal core's `#type: table` auto-escapes cell content, so today
   * a hostile string can't render as markup; this regex is defense in
   * depth against a future render path that uses `#markup` or
   * `#allowed_tags`. Worst case if drift: we reject a legitimate UUID
   * because of accidental whitespace.
   */
  private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  public function __construct(
    private readonly ImportJobStoreInterface $jobStore,
    private readonly ImportJobDispatcherInterface $jobDispatcher,
    private readonly UuidInterface $uuidGenerator,
    private readonly TimeInterface $time,
    private readonly FileSystemInterface $fileSystem,
    private readonly AccountInterface $currentUser,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly ImportPlannerInterface $importPlanner,
    private readonly PackageReaderInterface $packageReader,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.import.async.job_store'),
      $container->get('content_graph.import.async.job_dispatcher'),
      $container->get('uuid'),
      $container->get('datetime.time'),
      $container->get('file_system'),
      $container->get('current_user'),
      $container->get('logger.factory'),
      $container->get(ImportPlannerInterface::class),
      $container->get(PackageReaderInterface::class),
    );
  }

  /**
   * POST: receive a package, park the zip, enqueue a job.
   */
  public function receive(Request $request): JsonResponse {
    $uploadedFile = $request->files->get('package');
    if ($uploadedFile === NULL || !$uploadedFile->isValid()) {
      return $this->errorResponse(400, 'missing_package', 'Missing or invalid "package" multipart field.');
    }

    $packageSha256 = (string) $request->request->get('package_sha256', '');
    if (!preg_match('/^[a-f0-9]{64}$/', $packageSha256)) {
      return $this->errorResponse(400, 'invalid_sha256', 'package_sha256 must be 64 lowercase hex characters.');
    }

    $timestampRaw = $request->request->get('request_timestamp');
    if ($timestampRaw === NULL || !ctype_digit((string) $timestampRaw)) {
      return $this->errorResponse(400, 'missing_timestamp', 'request_timestamp must be a Unix epoch integer.');
    }
    $timestamp = (int) $timestampRaw;
    $skew = abs($this->time->getCurrentTime() - $timestamp);
    if ($skew > self::REPLAY_WINDOW_SECONDS) {
      // Defense in depth alongside HTTPS + request_id dedup. A
      // captured POST sat past this point is structurally refused;
      // the failure also surfaces clock-skew issues in logs.
      return $this->errorResponse(422, 'replay_window_exceeded', sprintf(
        'request_timestamp outside the +/- %d second window (skew: %d).',
        self::REPLAY_WINDOW_SECONDS,
        $skew,
      ));
    }

    $requestId = $request->request->get('request_id');
    if ($requestId !== NULL) {
      $requestId = (string) $requestId;
      if ($requestId === '' || strlen($requestId) > self::REQUEST_ID_MAX_LENGTH || !preg_match('/^[\\x20-\\x7E]+$/', $requestId)) {
        return $this->errorResponse(400, 'invalid_request_id', 'request_id must be 1..128 printable ASCII characters when present.');
      }
    }

    $rollbackOnFailure = TRUE;
    if ($request->request->has('rollback_on_failure')) {
      $rollbackOnFailure = (bool) (int) $request->request->get('rollback_on_failure');
    }

    $operatorUuid = $this->sanitizeOperatorUuid($request->request->get('operator_uuid'));
    if ($operatorUuid === FALSE) {
      return $this->errorResponse(400, 'invalid_operator_uuid', 'operator_uuid must be a UUID (8-4-4-4-12 hex with hyphens) when present.');
    }
    $note = $this->sanitizeNote($request->request->get('note'));

    // Ensure the parking directory exists and is writable. private://
    // misconfiguration is the most common deploy issue; refuse early
    // with 503 rather than failing mid-flow. prepareDirectory() takes
    // its first arg by reference (it can rewrite the URI for some
    // stream wrappers), so it needs an lvalue.
    $packagingDir = self::PACKAGE_DIRECTORY;
    if (!$this->fileSystem->prepareDirectory(
      $packagingDir,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      $this->loggerFactory->get('content_graph_remote')->error(
        'Parking directory @dir is not writable; refusing async import.',
        ['@dir' => $packagingDir],
      );
      return $this->errorResponse(503, 'private_filesystem_unavailable', 'Target site\'s private filesystem is not writable.');
    }

    $jobUuid = $this->uuidGenerator->generate();
    $packageUri = self::PACKAGE_DIRECTORY . '/' . $jobUuid . '.zip';
    $packagePath = $this->fileSystem->realpath($packageUri);
    if ($packagePath === FALSE) {
      // realpath() on private:// returns FALSE before the file exists.
      // Resolve the directory and append the filename instead.
      $dirPath = $this->fileSystem->realpath(self::PACKAGE_DIRECTORY);
      if ($dirPath === FALSE) {
        return $this->errorResponse(503, 'private_filesystem_unavailable', 'Could not resolve private filesystem path.');
      }
      $packagePath = $dirPath . '/' . $jobUuid . '.zip';
    }

    // Move the upload into private://. Symfony's UploadedFile->move()
    // moves the underlying temp file rather than buffering its bytes
    // through PHP memory.
    try {
      $uploadedFile->move(dirname($packagePath), basename($packagePath));
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('content_graph_remote')->error(
        'Failed to move uploaded package into private://: @msg',
        ['@msg' => $e->getMessage()],
      );
      return $this->errorResponse(500, 'storage_failed', 'Failed to persist the uploaded package.');
    }

    // Verify the sha256 of the persisted file against the
    // client-asserted hash. Mismatch could indicate transport
    // corruption OR a tamper attempt — either way, do not enqueue.
    $actualSha = hash_file('sha256', $packagePath);
    if (!hash_equals($packageSha256, $actualSha)) {
      @unlink($packagePath);
      return $this->errorResponse(422, 'sha256_mismatch', 'Computed sha256 of the upload does not match package_sha256.');
    }

    $packageSize = filesize($packagePath);
    if ($packageSize === FALSE) {
      @unlink($packagePath);
      return $this->errorResponse(500, 'size_unknown', 'Could not stat the persisted package.');
    }

    $job = $this->jobStore->createOrReturnExisting(
      jobUuid: $jobUuid,
      packageUri: $packageUri,
      packageSize: $packageSize,
      packageSha256: $actualSha,
      requestId: $requestId,
      rollbackOnFailure: $rollbackOnFailure,
      operatorUuid: $operatorUuid,
      receivedByUid: $this->authoritativeReceivedByUid(),
      note: $note,
    );

    if ($job->jobUuid !== $jobUuid) {
      // Dedup hit — an earlier POST with the same request_id won
      // the insert race. Our file is orphaned; clean it up.
      @unlink($packagePath);
      $this->loggerFactory->get('content_graph_remote')->info(
        'Async import dedup hit on request_id "@rid" — returning existing job @uuid',
        ['@rid' => $requestId, '@uuid' => $job->jobUuid],
      );
      return new JsonResponse($this->postSuccessPayload($job, $request), 200);
    }

    // Hand off to the queue. If dispatch fails, mark the job failed
    // immediately so a status poll surfaces the truth — leaving a
    // queued row with no enqueued message would deadlock the worker.
    try {
      $this->jobDispatcher->dispatch(new ImportPackageReceivedMessage($job->jobUuid));
    }
    catch (\Throwable $e) {
      $this->jobStore->markFailed(
        $job->jobUuid,
        \Drupal\content_graph\Import\Async\ImportJobFailureKind::ApplyError,
        NULL,
        sprintf('Dispatch failed at receive time: %s', $e->getMessage()),
      );
      @unlink($packagePath);
      return $this->errorResponse(500, 'dispatch_failed', 'Failed to enqueue the import job.');
    }

    return new JsonResponse($this->postSuccessPayload($job, $request), 202);
  }

  /**
   * POST: receive a package, run the planner in dry-run, return the
   * plan WITHOUT queueing.
   *
   * Same auth + replay protection + sha verification as `receive()`,
   * same multipart shape. The difference: after persisting to a temp
   * path under private://, we open the package, run the planner, and
   * delete the file. Nothing reaches the queue and the dispatch log
   * stays untouched.
   *
   * Returns the plan's summary (counts by status, preflight findings,
   * validation errors). The caller — typically a Send-to-remote
   * confirmation form on the source — renders the result so the
   * editor can decide whether to commit.
   *
   * Auth / replay / sha checks duplicate receive() inline rather than
   * extracting a shared helper; the duplication is shorter than the
   * helper-with-7-out-params would be, and keeps the two endpoints
   * independently auditable. If the auth flow diverges between them
   * later, splitting helps; merging now would couple them.
   */
  public function preview(Request $request): JsonResponse {
    $uploadedFile = $request->files->get('package');
    if ($uploadedFile === NULL || !$uploadedFile->isValid()) {
      return $this->errorResponse(400, 'missing_package', 'Missing or invalid "package" multipart field.');
    }
    $packageSha256 = (string) $request->request->get('package_sha256', '');
    if (!preg_match('/^[a-f0-9]{64}$/', $packageSha256)) {
      return $this->errorResponse(400, 'invalid_sha256', 'package_sha256 must be 64 lowercase hex characters.');
    }
    $timestampRaw = $request->request->get('request_timestamp');
    if ($timestampRaw === NULL || !ctype_digit((string) $timestampRaw)) {
      return $this->errorResponse(400, 'missing_timestamp', 'request_timestamp must be a Unix epoch integer.');
    }
    $skew = abs($this->time->getCurrentTime() - (int) $timestampRaw);
    if ($skew > self::REPLAY_WINDOW_SECONDS) {
      return $this->errorResponse(422, 'replay_window_exceeded', sprintf(
        'request_timestamp outside the +/- %d second window (skew: %d).',
        self::REPLAY_WINDOW_SECONDS,
        $skew,
      ));
    }

    $packagingDir = self::PACKAGE_DIRECTORY;
    if (!$this->fileSystem->prepareDirectory(
      $packagingDir,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      return $this->errorResponse(503, 'private_filesystem_unavailable', 'Target site\'s private filesystem is not writable.');
    }
    $previewUuid = $this->uuidGenerator->generate();
    $packageUri = self::PACKAGE_DIRECTORY . '/preview-' . $previewUuid . '.zip';
    $packagePath = $this->fileSystem->realpath($packageUri);
    if ($packagePath === FALSE) {
      $dirPath = $this->fileSystem->realpath(self::PACKAGE_DIRECTORY);
      if ($dirPath === FALSE) {
        return $this->errorResponse(503, 'private_filesystem_unavailable', 'Could not resolve private filesystem path.');
      }
      $packagePath = $dirPath . '/preview-' . $previewUuid . '.zip';
    }
    try {
      $uploadedFile->move(dirname($packagePath), basename($packagePath));
    }
    catch (\Throwable $e) {
      return $this->errorResponse(500, 'storage_failed', 'Failed to persist the uploaded package.');
    }
    $actualSha = hash_file('sha256', $packagePath);
    if (!hash_equals($packageSha256, $actualSha)) {
      @unlink($packagePath);
      return $this->errorResponse(422, 'sha256_mismatch', 'Computed sha256 of the upload does not match package_sha256.');
    }

    try {
      $plan = $this->importPlanner->plan($packagePath);
    }
    catch (\Throwable $e) {
      @unlink($packagePath);
      $this->loggerFactory->get('content_graph_remote')->warning('Preview planner failed: @msg', ['@msg' => $e->getMessage()]);
      return $this->errorResponse(500, 'planner_failed', 'Planner failed to evaluate the package.');
    }
    @unlink($packagePath);

    return new JsonResponse([
      'package_uuid' => $plan->packageUuid,
      'validation' => $plan->validation,
      'preflight' => $plan->preflight,
      'counts_by_status' => $plan->countsByStatus(),
      'can_apply' => $plan->canApply(),
      'items' => array_map(
        static fn ($item) => [
          'entity_type' => $item->entityType,
          'uuid' => $item->uuid,
          'bundle' => $item->bundle,
          'status' => $item->status->value,
          'reason' => $item->reason,
        ],
        $plan->items,
      ),
    ], 200);
  }

  /**
   * GET: return status for one job_uuid.
   */
  public function status(string $job_uuid, Request $request): JsonResponse {
    $job = $this->jobStore->load($job_uuid);
    if ($job === NULL) {
      return $this->errorResponse(404, 'job_not_found', 'Unknown job_uuid.');
    }
    if (!$this->statusTokenMatches($job, $request)) {
      // Constant-time compare; do not leak whether the uuid was
      // valid or the token was invalid via response shape.
      return $this->errorResponse(403, 'forbidden', 'Status token mismatch.');
    }
    return new JsonResponse($this->statusPayload($job), 200);
  }

  /**
   * DELETE: cancel a queued job.
   */
  public function cancel(string $job_uuid, Request $request): JsonResponse {
    $job = $this->jobStore->load($job_uuid);
    if ($job === NULL) {
      return $this->errorResponse(404, 'job_not_found', 'Unknown job_uuid.');
    }
    if (!$this->statusTokenMatches($job, $request)) {
      return $this->errorResponse(403, 'forbidden', 'Status token mismatch.');
    }
    if ($job->status !== ImportJobStatus::Queued) {
      // Mid-job cancellation isn't supported in v1; the applier
      // doesn't have a cooperative-cancel hook.
      return $this->errorResponse(409, 'not_cancellable', sprintf(
        'Job is in state "%s" — only queued jobs can be cancelled.',
        $job->status->value,
      ));
    }
    $cancelled = $this->jobStore->cancelQueued($job_uuid);
    if (!$cancelled) {
      // Race: status changed between load and cancel. Re-read and
      // surface the truth.
      $job = $this->jobStore->load($job_uuid);
      return $this->errorResponse(409, 'cancel_race_lost', sprintf(
        'Job transitioned out of queued during cancel (current state: %s).',
        $job?->status->value ?? 'unknown',
      ));
    }
    // Delete the parked zip — won't be processed now.
    $packagePath = $this->fileSystem->realpath($job->packageUri);
    if ($packagePath !== FALSE && file_exists($packagePath)) {
      @unlink($packagePath);
    }
    return new JsonResponse(['job_uuid' => $job_uuid, 'status' => 'cancelled'], 200);
  }

  /**
   * Compares the inbound status token against the job's, constant-time.
   *
   * `hash_equals()` is the canonical PHP constant-time comparison
   * for secret strings. Anything else (==, ===) leaks token length
   * and prefix via timing.
   */
  private function statusTokenMatches(ImportJob $job, Request $request): bool {
    $providedToken = $request->headers->get('X-Content-Graph-Status-Token', '');
    return is_string($providedToken)
      && strlen($providedToken) === strlen($job->statusToken)
      && hash_equals($job->statusToken, $providedToken);
  }

  /**
   * Returns the post-receive 202 (or dedup 200) payload.
   */
  private function postSuccessPayload(ImportJob $job, Request $request): array {
    $statusUrl = $request->getSchemeAndHttpHost() . '/content-graph/import-job/' . $job->jobUuid;
    return [
      'job_uuid' => $job->jobUuid,
      'status_token' => $job->statusToken,
      'status_url' => $statusUrl,
      'package_size' => $job->packageSize,
      'package_sha256' => $job->packageSha256,
      'queued_at' => $job->receivedAt,
    ];
  }

  /**
   * Returns the status payload for a GET / poll response.
   *
   * Shape varies by state per the plan: queued/processing show
   * progress counters; terminal jobs include the full report.
   * Status token is NEVER echoed back here regardless of state.
   */
  private function statusPayload(ImportJob $job): array {
    $base = [
      'job_uuid' => $job->jobUuid,
      'status' => $job->status->value,
      'received_at' => $job->receivedAt,
      'started_at' => $job->startedAt,
      'completed_at' => $job->completedAt,
      'package_size' => $job->packageSize,
    ];
    if ($job->status === ImportJobStatus::Processing) {
      $base['progress'] = [
        'current' => $job->progressCurrent,
        'total' => $job->progressTotal,
      ];
    }
    if ($job->isTerminal()) {
      $base['report'] = $job->report;
      if ($job->failureKind !== NULL) {
        $base['failure_kind'] = $job->failureKind;
      }
    }
    return $base;
  }

  /**
   * Resolves the authoritative authorization principal.
   *
   * The `received_by_uid` column is the only authoritative
   * authorization identity on the job row. `operator_uuid` from the
   * multipart is audit-only — it identifies the SOURCE site for log
   * correlation, but the actual permission check was done by the
   * route's `_permission` requirement on this UID.
   */
  private function authoritativeReceivedByUid(): ?int {
    $uid = (int) $this->currentUser->id();
    return $uid > 0 ? $uid : NULL;
  }

  /**
   * Builds a JSON error response with a stable error token.
   *
   * The `error` field is a short token usable by clients for
   * programmatic branching. The `message` field is for humans /
   * logs; clients should not parse it.
   */
  private function errorResponse(int $status, string $token, string $message): JsonResponse {
    return new JsonResponse([
      'error' => $token,
      'message' => $message,
    ], $status);
  }

  /**
   * Validates and normalizes a multipart `operator_uuid` field.
   *
   * Returns `NULL` when empty (legitimate — the field is optional);
   * the validated string when shape-compliant; `FALSE` when the
   * caller supplied a non-empty value that isn't UUID-shaped (the
   * caller signals 400). Trinary return because we need to
   * distinguish "absent" (NULL, success) from "malformed" (FALSE,
   * reject).
   */
  private function sanitizeOperatorUuid(mixed $raw): null|false|string {
    if ($raw === NULL || $raw === '') {
      return NULL;
    }
    if (!is_string($raw)) {
      return FALSE;
    }
    return preg_match(self::UUID_PATTERN, $raw) === 1 ? $raw : FALSE;
  }

  /**
   * Strips HTML tags from a multipart `note` field and truncates to
   * the DB column width.
   *
   * `strip_tags()` removes any embedded HTML rather than escaping it
   * — operators typing notes don't expect markup to survive. The
   * truncation matches `content_graph_staging_dispatch.note`'s 512-
   * char VARCHAR so the receiver and source agree on the storable
   * length.
   *
   * Output-render paths today rely on Drupal's auto-escape (table
   * cells, `@` placeholders in `t()`). This input-side strip is
   * defense in depth — a future render-path change to `#markup` or
   * `#allowed_tags` can't introduce XSS through the note field
   * because the value never carries tags after this point.
   */
  private function sanitizeNote(mixed $raw): ?string {
    if ($raw === NULL || $raw === '') {
      return NULL;
    }
    $stripped = strip_tags((string) $raw);
    if ($stripped === '') {
      return NULL;
    }
    return mb_substr($stripped, 0, self::NOTE_MAX_LENGTH);
  }

}
