<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\content_graph\Import\ImportApplyReport;
use Drupal\content_graph\Import\ImportPlan;
use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\Entity\File;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Admin form for uploading and applying promotion packages.
 *
 * Two-button workflow against one uploaded file:
 *
 *   1. Operator uploads the zip via Drupal's managed_file element. The
 *      element keeps the upload between rebuilds so Preview + Apply
 *      reuse the same file without re-upload.
 *   2. "Preview plan" runs the planner and renders the apply-safe flag,
 *      per-status counts, preflight findings, and validation errors.
 *   3. "Apply" runs the orchestrator. Disabled when the plan blocks
 *      apply; only available once a clean preview has been seen.
 *
 * Heavy applies should still use Drush cgia so the work survives the
 * web server's execution-time limit.
 */
final class ContentGraphImportForm extends FormBase {

  /**
   * Base URI for uploaded import packages.
   *
   * Private:// is required (not temporary://) so even a misconfigured
   * docroot can't expose uploads via the web — private:// is access-
   * controlled by Drupal's file controller and required to live outside
   * the docroot by Drupal's own setup rules. Mirrors the staging
   * dispatcher's OUTBOUND_DIR_URI posture (ADR 0003 §5).
   */
  public const UPLOAD_BASE_URI = 'private://cg-import';

  /**
   * Cap on plan rows rendered before deferring to Drush.
   *
   * A whole-graph package plans thousands of creates, and a table that
   * long is neither readable nor cheap to render.
   */
  private const MAX_PLAN_ROWS = 200;

  public function __construct(
    protected ImportPlannerInterface $planner,
    protected ImportApplierInterface $applier,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected AccountInterface $currentUser,
    protected LoggerChannelInterface $logger,
    protected StreamWrapperManagerInterface $streamWrapperManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(ImportPlannerInterface::class),
      $container->get(ImportApplierInterface::class),
      $container->get('entity_type.manager'),
      $container->get('file_system'),
      $container->get('current_user'),
      $container->get('logger.channel.content_graph'),
      $container->get('stream_wrapper_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    // Per-form-instance upload subdirectory. Two problems this solves:
    //
    // 1. Re-uploading the same filename (homepage.zip → homepage.zip)
    //    fails with "Enter a unique file URI" because Drupal's File
    //    entity has a uniqueness constraint on `uri`. Even after the
    //    form errors out or the import finishes, the file_managed row
    //    can stick around (especially if the form is rebuilt mid-flow)
    //    and block the next upload at the same URI.
    // 2. A fresh site may not have temporary://cg-import/ yet — managed_file
    //    SHOULD create it but failures here are awful to debug.
    //
    // A subdirectory keyed by form_build_id keeps each form instance's
    // uploads in their own namespace; collisions only happen within
    // a single form-build cycle (which is the same upload anyway).
    if (!$form_state->has('upload_subdir')) {
      $form_state->set('upload_subdir', bin2hex(random_bytes(12)));
    }
    $uploadLocation = self::UPLOAD_BASE_URI . '/' . $form_state->get('upload_subdir');
    if (!$this->ensureUploadDirectory($uploadLocation)) {
      // Rendering the upload widget against a location that cannot hold
      // the file only produces a second, more confusing failure once
      // the operator picks a zip. The error above says what to fix.
      $form['unavailable'] = [
        '#markup' => '<p>' . $this->t('Package import is unavailable until private file storage is configured.') . '</p>',
      ];
      return $form;
    }

    $form['package'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Promotion package'),
      '#description' => $this->t('A .zip produced by the Promote content form or by Drush cgxp.'),
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'zip'],
      ],
      '#upload_location' => $uploadLocation,
      '#required' => TRUE,
    ];

    $form['no_rollback'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Disable automatic rollback'),
      '#description' => $this->t('Leaves applied entities and asset bytes in place when an apply fails partway through. Default: rollback on partial failure.'),
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Preview plan'),
      '#submit' => ['::submitPreview'],
    ];

    $plan = $form_state->get('plan');
    $form['actions']['apply'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply package'),
      '#submit' => ['::submitApply'],
      // Disabled until a plan has been previewed and is apply-safe.
      '#disabled' => !($plan instanceof ImportPlan && $plan->canApply()),
    ];

    if ($plan instanceof ImportPlan) {
      $form['plan'] = $this->renderPlan($plan);
    }
    if ($report = $form_state->get('report')) {
      $form['report'] = $this->renderReport($report);
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Runs the planner against the uploaded package and stores the plan.
   */
  public function submitPreview(array &$form, FormStateInterface $form_state): void {
    $path = $this->resolveUploadedPath($form_state);
    if ($path === NULL) {
      $form_state->setRebuild(TRUE);
      return;
    }
    $plan = $this->planner->plan($path);
    $form_state->set('plan', $plan);
    $form_state->set('report', NULL);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Runs the applier against the uploaded package and stores the report.
   *
   * Cleans up the uploaded zip after the apply finishes — success
   * OR failure — so the temporary directory doesn't accumulate
   * stale archives. The try/finally guarantees cleanup even if the
   * applier throws mid-flow.
   */
  public function submitApply(array &$form, FormStateInterface $form_state): void {
    $path = $this->resolveUploadedPath($form_state);
    if ($path === NULL) {
      $form_state->setRebuild(TRUE);
      return;
    }
    try {
      $report = $this->applier->apply(
        packagePath: $path,
        operatorUuid: $this->operatorUuid(),
        progress: NULL,
        rollbackOnFailure: !((bool) $form_state->getValue('no_rollback')),
      );
      $form_state->set('report', $report);
      $this->logger->notice(
        'Import apply by uid=@uid: package=@pkg started=@started completed=@completed rolled_back=@rb',
        [
          '@uid' => $this->currentUser->id(),
          '@pkg' => $report->packageUuid,
          '@started' => $report->started ? 'y' : 'n',
          '@completed' => $report->completed ? 'y' : 'n',
          '@rb' => $report->rolledBack ? 'y' : 'n',
        ],
      );
      // Re-plan so the apply button updates if the user wants to retry.
      $form_state->set('plan', $this->planner->plan($path));
    }
    catch (\Throwable $e) {
      $this->logger->error(
        'Import apply by uid=@uid threw: @msg',
        ['@uid' => $this->currentUser->id(), '@msg' => $e->getMessage()],
      );
      throw $e;
    }
    finally {
      $this->cleanupUpload($form_state);
      $form_state->setRebuild(TRUE);
    }
  }

  /**
   * Creates the upload directory under private:// if missing.
   *
   * Refuses (hard) when private:// is unconfigured, same posture as
   * the staging dispatcher (ADR 0003 §5). Falling back to temporary://
   * would risk web-reachable uploads on a misconfigured docroot.
   * Operators must set $settings['file_private_path'] before the
   * import form is usable; setup-time inconvenience beats irreversible
   * exposure of arbitrary package contents.
   *
   * The scheme is checked before the directory is prepared. Core only
   * registers stream_wrapper.private when file_private_path is set at
   * container build time (CoreServiceProvider::register()), so a site
   * that sets it without rebuilding the container still has no private
   * wrapper. Handing such a URI to prepareDirectory() reaches is_dir()
   * with an unregistered scheme, and PHP's "Unable to find the wrapper"
   * warning buries the actionable message below it.
   *
   * @return bool
   *   TRUE when the directory is ready to receive uploads.
   */
  private function ensureUploadDirectory(string $uri): bool {
    if (!$this->streamWrapperManager->isValidScheme('private')) {
      $this->messenger()->addError($this->t(
        "private:// is not available on this site, so import uploads cannot be staged securely. Set <code>@setting</code> in settings.php, then rebuild the cache so the container registers the wrapper.",
        ['@setting' => '$settings[\'file_private_path\']'],
      ));
      return FALSE;
    }
    if (!$this->fileSystem->prepareDirectory(
      $uri,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      $this->messenger()->addError($this->t(
        'The import upload directory @uri could not be created or is not writable.',
        ['@uri' => $uri],
      ));
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Returns the real-disk path of the uploaded zip, or NULL on error.
   *
   * Defense-in-depth checks applied before returning the path:
   *
   * 1. **Ownership check** — refuse to process a file whose owner
   *    doesn't match the current user. Session-hijack mitigation; in
   *    a clean session this is always a no-op.
   * 2. **Magic-byte check** — verify the file actually starts with
   *    the zip header (`PK\x03\x04` or `PK\x05\x06` for empty
   *    archives) before letting the planner near it. The
   *    `FileExtension` upload validator only checks `.zip`; a
   *    renamed `.php.zip` polyglot would pass extension but fail
   *    here.
   * 3. **Audit log entry** — every successful upload load is logged
   *    with operator UID + file URI + sha256 + size so forensics
   *    has a paper trail even when nothing malicious got through.
   *
   * Also marks the file as temporary so Drupal's standard
   * `file.settings:temporary_maximum_age` cron sweeps abandoned
   * uploads (preview without apply, browser-close).
   */
  private function resolveUploadedPath(FormStateInterface $form_state): ?string {
    $fids = (array) $form_state->getValue('package', []);
    $fid = reset($fids);
    if (!$fid) {
      $this->messenger()->addError($this->t('Upload a package first.'));
      return NULL;
    }
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File) {
      $this->messenger()->addError($this->t('Uploaded file could not be loaded.'));
      return NULL;
    }
    if ((int) $file->getOwnerId() !== (int) $this->currentUser->id()) {
      // Hard refuse — even site admin doesn't get to import a file
      // uploaded by another user. The realistic vector for this is
      // session hijacking; logging at warning level surfaces it for
      // forensics.
      $this->logger->warning(
        'Import upload owner mismatch: file fid=@fid owner_uid=@owner submitted_by_uid=@submitter — rejected.',
        [
          '@fid' => $fid,
          '@owner' => $file->getOwnerId(),
          '@submitter' => $this->currentUser->id(),
        ],
      );
      $this->messenger()->addError($this->t('Upload ownership mismatch — refusing to import a file uploaded by another user.'));
      return NULL;
    }
    if ($file->isPermanent()) {
      // Mark temporary so Drupal's cron sweeps abandoned uploads (see
      // docblock).
      $file->setTemporary();
      $file->save();
    }
    $real = $this->fileSystem->realpath($file->getFileUri());
    if ($real === FALSE) {
      $this->messenger()->addError($this->t('Uploaded file has no real-disk path.'));
      return NULL;
    }
    if (!$this->looksLikeZip($real)) {
      $this->logger->warning(
        'Import upload rejected: file @uri (fid=@fid) does not have a zip magic-byte header.',
        ['@uri' => $file->getFileUri(), '@fid' => $fid],
      );
      $this->messenger()->addError($this->t('Uploaded file is not a valid zip archive.'));
      return NULL;
    }
    // Audit trail — operator + sha256 + size logged before any
    // planner / applier work happens. info-level: visible by default
    // in dblog but doesn't spam at warning.
    $sha = hash_file('sha256', $real);
    $this->logger->info(
      'Import upload accepted: uid=@uid uri=@uri sha256=@sha bytes=@bytes',
      [
        '@uid' => $this->currentUser->id(),
        '@uri' => $file->getFileUri(),
        '@sha' => $sha,
        '@bytes' => (int) filesize($real),
      ],
    );
    return $real;
  }

  /**
   * Checks the first four bytes for a zip header.
   *
   * Zip archives start with the local-file-header signature
   * `PK\x03\x04`, or the end-of-central-directory record
   * `PK\x05\x06` for empty archives. Anything else — a renamed PDF,
   * a polyglot, a corrupted upload — fails this check before the
   * file reaches the planner. Cheap (4 bytes) and catches the
   * common "renamed extension" mistake at upload time instead of
   * as an opaque planner failure later.
   */
  private function looksLikeZip(string $path): bool {
    $handle = @fopen($path, 'rb');
    if ($handle === FALSE) {
      return FALSE;
    }
    $head = (string) fread($handle, 4);
    fclose($handle);
    return $head === "PK\x03\x04" || $head === "PK\x05\x06";
  }

  /**
   * Deletes the uploaded file + its per-form subdirectory.
   *
   * Called from submitApply's finally so cleanup runs whether apply
   * succeeded, failed, or threw. Errors are logged but never
   * re-thrown — losing one temp file is not worth surfacing as a
   * user-visible error after a successful apply.
   */
  private function cleanupUpload(FormStateInterface $form_state): void {
    $fids = (array) $form_state->getValue('package', []);
    $fid = reset($fids);
    if ($fid) {
      try {
        $file = $this->entityTypeManager->getStorage('file')->load($fid);
        if ($file instanceof File) {
          $file->delete();
        }
      }
      catch (\Throwable $e) {
        // Cron retention will catch it eventually; don't fail the
        // user-facing flow on a cleanup hiccup.
      }
    }
    // Remove the per-form subdirectory if empty. We don't recurse —
    // anything still inside means another upload happened concurrently
    // and cron retention will handle it.
    $subdir = $form_state->get('upload_subdir');
    if (is_string($subdir) && $subdir !== '') {
      $real = $this->fileSystem->realpath('temporary://cg-import/' . $subdir);
      if (is_string($real) && is_dir($real)) {
        @rmdir($real);
      }
    }
  }

  /**
   * Renders the plan summary.
   */
  private function renderPlan(ImportPlan $plan): array {
    $rows = [];
    foreach ($plan->countsByStatus() as $status => $count) {
      $rows[] = [$status, $count];
    }
    $build = [
      '#type' => 'details',
      '#title' => $this->t('Plan'),
      '#open' => TRUE,
    ];
    $build['summary'] = [
      '#markup' => '<p><strong>'
      . $this->t('Apply-safe: @s', ['@s' => $plan->canApply() ? 'yes' : 'no'])
      . '</strong></p>',
    ];
    $build['counts'] = [
      '#type' => 'table',
      '#header' => [$this->t('Status'), $this->t('Count')],
      '#rows' => $rows,
      '#empty' => $this->t('No plan items.'),
    ];
    if (!$plan->validation['valid']) {
      $build['validation'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Validation errors'),
        '#items' => array_map(static fn ($e) => htmlspecialchars((string) $e, ENT_QUOTES, 'UTF-8'), $plan->validation['errors']),
      ];
    }
    if (!$plan->preflight['passed']) {
      $build['preflight'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Preflight findings'),
        '#items' => array_map(static fn ($f) => htmlspecialchars((string) ($f['message'] ?? ''), ENT_QUOTES, 'UTF-8'), $plan->preflight['findings']),
      ];
    }
    $build['items'] = $this->renderPlanItems($plan);
    return $build;
  }

  /**
   * Renders the per-item detail behind the status counts.
   *
   * A count on its own cannot be acted on: "3 conflicts" does not say
   * which content, nor what diverged, so the operator's next move is to
   * leave the screen and run Drush. Every plan item already carries its
   * entity type, bundle, UUID, reason and field-level diff, so the
   * detail costs one render rather than any new planning work.
   *
   * Identical items are counted, not listed. They are the bulk of a
   * typical plan and there is nothing to decide about them.
   */
  private function renderPlanItems(ImportPlan $plan): array {
    $actionable = array_values(array_filter(
      $plan->items,
      static fn (ImportPlanItem $item): bool => $item->status !== PlanItemStatus::SkipIdentical,
    ));
    $identical = count($plan->items) - count($actionable);

    if ($actionable === []) {
      return [
        '#markup' => '<p>' . $this->t(
          'Every one of the @n packaged entities already matches this site.',
          ['@n' => count($plan->items)],
        ) . '</p>',
      ];
    }

    // Blocking first: those decide whether the apply can run at all.
    usort($actionable, static function (ImportPlanItem $a, ImportPlanItem $b): int {
      return [$b->status->isBlocking(), $a->status->value, $a->entityType, $a->uuid]
        <=> [$a->status->isBlocking(), $b->status->value, $b->entityType, $b->uuid];
    });

    $shown = array_slice($actionable, 0, self::MAX_PLAN_ROWS);
    $labels = $this->resolveLabels($shown);

    $rows = [];
    foreach ($shown as $item) {
      $key = $item->entityType . ':' . $item->uuid;
      $rows[] = [
        ['data' => $item->status->value],
        // Unbundled types report their own id as the bundle, and
        // "cohesion_layout / cohesion_layout" is just noise.
        [
          'data' => ($item->bundle !== NULL && $item->bundle !== '' && $item->bundle !== $item->entityType)
            ? $item->entityType . ' / ' . $item->bundle
            : $item->entityType,
        ],
        ['data' => $labels[$key] ?? ['#markup' => '<em>' . $this->t('not on this site') . '</em>']],
        ['data' => ['#markup' => '<code>' . htmlspecialchars($item->uuid, ENT_QUOTES, 'UTF-8') . '</code>']],
        ['data' => $this->describeItem($item)],
      ];
    }

    $build = [
      '#type' => 'table',
      '#header' => [
        $this->t('Status'),
        $this->t('Type / bundle'),
        $this->t('Content'),
        $this->t('UUID'),
        $this->t('What differs'),
      ],
      '#rows' => $rows,
      '#caption' => $this->t('Items needing attention'),
    ];

    $notes = [];
    if ($identical > 0) {
      $notes[] = $this->t('@n identical item(s) not listed.', ['@n' => $identical]);
    }
    if (count($actionable) > self::MAX_PLAN_ROWS) {
      $notes[] = $this->t(
        'Showing the first @shown of @total. Run <code>drush cgip</code> on this package for the full list.',
        ['@shown' => self::MAX_PLAN_ROWS, '@total' => count($actionable)],
      );
    }
    if ($notes === []) {
      return $build;
    }
    return [
      'table' => $build,
      'notes' => [
        '#markup' => '<p>' . implode(' ', array_map(static fn ($n) => (string) $n, $notes)) . '</p>',
      ],
    ];
  }

  /**
   * Explains one item: its reason, plus which fields diverged.
   *
   * The field names are what make a conflict resolvable. Without them
   * the operator is told the target changed but not where, which is the
   * difference between an explanation and a refusal.
   */
  private function describeItem(ImportPlanItem $item): array {
    $parts = [];
    if ($item->reason !== NULL && $item->reason !== '') {
      $parts[] = htmlspecialchars($item->reason, ENT_QUOTES, 'UTF-8');
    }
    $diff = $item->detail['diff'] ?? [];
    if (is_array($diff) && $diff !== []) {
      $fields = [];
      foreach ($diff as $entry) {
        $name = (string) ($entry['field'] ?? '');
        if ($name === '') {
          continue;
        }
        // A field the hash ignores cannot be why this item diverged, so
        // flag it rather than let it read as a cause.
        $fields[] = empty($entry['affects_hash'])
          ? $name . ' (not hashed)'
          : $name;
      }
      if ($fields !== []) {
        $parts[] = '<strong>' . $this->t('Fields:') . '</strong> '
          . htmlspecialchars(implode(', ', $fields), ENT_QUOTES, 'UTF-8');
      }
    }
    return ['#markup' => $parts === [] ? '' : implode('<br />', $parts)];
  }

  /**
   * Resolves plan items to a label, linked when the entity has a URL.
   *
   * Loaded one query per entity type rather than one per item: a plan
   * can carry thousands of rows and this runs on every rebuild of the
   * form.
   *
   * @param list<ImportPlanItem> $items
   *   The items to resolve.
   *
   * @return array<string, array>
   *   Render arrays keyed by "entity_type:uuid".
   */
  private function resolveLabels(array $items): array {
    $byType = [];
    foreach ($items as $item) {
      $byType[$item->entityType][] = $item->uuid;
    }

    $out = [];
    foreach ($byType as $entityType => $uuids) {
      if (!$this->entityTypeManager->hasDefinition($entityType)) {
        continue;
      }
      try {
        $entities = $this->entityTypeManager->getStorage($entityType)
          ->loadByProperties(['uuid' => array_values(array_unique($uuids))]);
      }
      catch (\Throwable) {
        // A type without a uuid key, or storage that cannot query it.
        // The UUID column still identifies the row.
        continue;
      }
      foreach ($entities as $entity) {
        // Site Studio layouts and other satellite entities have no
        // label, and a blank cell reads as a rendering failure rather
        // than as an entity that simply has no name. The local ID at
        // least identifies the row on this site.
        $label = trim((string) $entity->label());
        if ($label === '') {
          $label = sprintf('%s %s', $entityType, (string) $entity->id());
        }
        $key = $entityType . ':' . (string) $entity->uuid();
        $out[$key] = ['#markup' => htmlspecialchars($label, ENT_QUOTES, 'UTF-8')];
        if ($entity->hasLinkTemplate('canonical')) {
          $out[$key] = [
            '#type' => 'link',
            '#title' => $label,
            '#url' => $entity->toUrl(),
            '#attributes' => ['target' => '_blank'],
          ];
        }
      }
    }
    return $out;
  }

  /**
   * Renders an apply report.
   */
  private function renderReport(ImportApplyReport $report): array {
    $counts = $report->countsBySuccess();
    $build = [
      '#type' => 'details',
      '#title' => $this->t('Apply report'),
      '#open' => TRUE,
    ];
    $build['summary'] = [
      '#markup' => '<p>' . $this->t(
        'Completed: @c, rolled back: @r, created: @cr, revised: @rv, skipped: @sk, failed: @f',
        [
          '@c' => $report->completed ? 'yes' : 'no',
          '@r' => $report->rolledBack ? 'yes' : 'no',
          '@cr' => $counts['created'],
          '@rv' => $counts['revised'],
          '@sk' => $counts['skipped'],
          '@f' => $counts['failed'],
        ],
      ) . '</p>',
    ];
    if ($report->abortReason !== NULL) {
      $build['abort'] = [
        '#markup' => '<p><strong>' . $this->t('Abort reason:') . '</strong> '
        . htmlspecialchars($report->abortReason, ENT_QUOTES, 'UTF-8')
        . '</p>',
      ];
    }
    if ($report->warnings !== []) {
      $build['warnings'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Warnings'),
        '#items' => array_map(static fn ($w) => htmlspecialchars((string) $w, ENT_QUOTES, 'UTF-8'), $report->warnings),
      ];
    }
    return $build;
  }

  /**
   * Returns the current user's UUID for audit attribution.
   */
  private function operatorUuid(): ?string {
    $account = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return $account instanceof EntityInterface ? (string) $account->uuid() : NULL;
  }

}
