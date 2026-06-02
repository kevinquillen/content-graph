<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\content_graph\Import\ImportApplyReport;
use Drupal\content_graph\Import\ImportPlan;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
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

  public function __construct(
    private readonly ImportPlannerInterface $planner,
    private readonly ImportApplierInterface $applier,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly AccountInterface $currentUser,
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
    $uploadLocation = 'temporary://cg-import/' . $form_state->get('upload_subdir');
    $this->ensureUploadDirectory($uploadLocation);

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
      // Re-plan so the apply button updates if the user wants to retry.
      $form_state->set('plan', $this->planner->plan($path));
    }
    finally {
      $this->cleanupUpload($form_state);
      $form_state->setRebuild(TRUE);
    }
  }

  /**
   * Creates the upload directory under temporary:// if missing.
   *
   * `managed_file` is supposed to create the upload location lazily,
   * but failures here surface as opaque errors ("could not move file")
   * that are hard to debug. Calling prepareDirectory explicitly in
   * buildForm() means setup problems surface at form render with a
   * clear message rather than at upload time as a generic move-failed.
   */
  private function ensureUploadDirectory(string $uri): void {
    if (!$this->fileSystem->prepareDirectory(
      $uri,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      // Site's temporary:// is misconfigured or read-only — surface
      // the cause once at form render rather than letting the
      // managed_file widget fail opaquely later.
      $this->messenger()->addError($this->t(
        'Upload directory @uri could not be created. Check the site\'s temporary file path setting.',
        ['@uri' => $uri],
      ));
    }
  }

  /**
   * Returns the real-disk path of the uploaded zip, or NULL on error.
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
    // Mark the file as temporary — managed_file defaults to permanent
    // status, which means abandoned uploads (user previews then walks
    // away) would never be cleaned up by Drupal core's cron. Marking
    // temporary opts into the standard
    // `file.settings:temporary_maximum_age` sweep (default 6h).
    // submitApply ALSO deletes explicitly for the happy path; this is
    // the safety net.
    if ($file->isPermanent()) {
      $file->setTemporary();
      $file->save();
    }
    $real = $this->fileSystem->realpath($file->getFileUri());
    if ($real === FALSE) {
      $this->messenger()->addError($this->t('Uploaded file has no real-disk path.'));
      return NULL;
    }
    return $real;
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
    return $build;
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
