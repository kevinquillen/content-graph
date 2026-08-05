<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\Core\Entity\EntityInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph_staging\Trash\TrashChangeTracker;
use Drupal\Core\Session\AccountInterface;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One-entity Send to remote form.
 *
 * Reached from the per-entity operation link. Shows the destination
 * picker + note field; on submit, dispatches the single entity
 * through StagingDispatcher.
 */
final class SendEntityForm extends FormBase {

  public function __construct(
    protected StagingDispatcherInterface $dispatcher,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected TrashAwareLoader $trashAwareLoader,
    protected TrashChangeTracker $trashChanges,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(StagingDispatcherInterface::class),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get(TrashAwareLoader::class),
      $container->get(TrashChangeTracker::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_staging_send_entity_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $entity_type = '', string $uuid = ''): array {
    $entity = $this->loadEntity($entity_type, $uuid);
    $form_state->set('entity_type', $entity_type);
    $form_state->set('uuid', $uuid);

    $destinations = $this->loadDestinationOptions();

    $form['summary'] = [
      '#markup' => '<p>' . $this->t('Send <strong>@label</strong> (@type) and its closure to a remote destination.', [
        '@label' => $entity->label(),
        '@type' => $entity->getEntityTypeId(),
      ]) . '</p>',
    ];

    if ($destinations === []) {
      $form['no_destinations'] = [
        '#markup' => '<p>' . $this->t('No remote destinations are configured. <a href=":url">Add one</a> first.', [
          ':url' => Url::fromRoute('entity.staging_destination.collection')->toString(),
        ]) . '</p>',
      ];
      return $form;
    }

    $form['destination_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Destination'),
      '#options' => $destinations,
      '#required' => TRUE,
    ];

    $form['note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Note'),
      '#description' => $this->t('Optional note shown in the remote import job listing. Max 512 chars.'),
      '#maxlength' => 512,
      '#rows' => 2,
    ];

    $form['include_pending_trash'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include pending Trash changes'),
      '#description' => $this->t('Adds content trashed or restored since this destination last completed a Trash-bearing dispatch.'),
      '#default_value' => $form_state->get('preview_include_pending_trash') ?? TRUE,
    ];

    // Two-step preview flow: when a preview result is stashed in
    // form_state (from a previous "Preview" submit), render the
    // diff above the actions and swap "Send" for "Confirm send".
    $preview = $form_state->get('preview_result');
    if (is_array($preview)) {
      $form['preview'] = $this->renderPreview($preview);
      $form['actions'] = [
        '#type' => 'actions',
        'confirm' => [
          '#type' => 'submit',
          '#value' => $this->t('Confirm send'),
          '#button_type' => 'primary',
          '#submit' => ['::submitForm'],
          '#name' => 'op_confirm',
        ],
        'reset' => [
          '#type' => 'submit',
          '#value' => $this->t('Change selection'),
          '#submit' => ['::resetPreview'],
          '#limit_validation_errors' => [],
          '#name' => 'op_reset',
        ],
        'cancel' => [
          '#type' => 'link',
          '#title' => $this->t('Cancel'),
          '#url' => $entity->toUrl('canonical'),
          '#attributes' => ['class' => ['button']],
        ],
      ];
      return $form;
    }

    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Send'),
        '#button_type' => 'primary',
        '#name' => 'op_send',
      ],
      'preview' => [
        '#type' => 'submit',
        '#value' => $this->t('Preview'),
        '#submit' => ['::submitPreview'],
        '#name' => 'op_preview',
      ],
      'cancel' => [
        '#type' => 'link',
        '#title' => $this->t('Cancel'),
        '#url' => $entity->toUrl('canonical'),
        '#attributes' => ['class' => ['button']],
      ],
    ];

    return $form;
  }

  /**
   * Submit handler for the Preview button.
   *
   * Runs the dispatcher in preview mode, stashes the result + the
   * current form values in form_state, and rebuilds so buildForm
   * renders the diff plus a Confirm-send button.
   */
  public function submitPreview(array &$form, FormStateInterface $form_state): void {
    $entityType = (string) $form_state->get('entity_type');
    $uuid = (string) $form_state->get('uuid');
    $destinationId = (string) $form_state->getValue('destination_id', '');
    $note = (string) $form_state->getValue('note', '');
    $includePendingTrash = (bool) $form_state->getValue('include_pending_trash', TRUE);
    try {
      $preview = $this->dispatcher->preview(
        [['entity_type' => $entityType, 'uuid' => $uuid]],
        $destinationId,
        includePendingTrash: $includePendingTrash,
      );
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($this->t('Preview failed: @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    $form_state->set('preview_result', $preview);
    $form_state->set('preview_destination_id', $destinationId);
    $form_state->set('preview_note', $note);
    $form_state->set('preview_include_pending_trash', $includePendingTrash);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Drops the stashed preview so buildForm renders the picker again.
   *
   * Submit handler for the "Change selection" button.
   */
  public function resetPreview(array &$form, FormStateInterface $form_state): void {
    $form_state->set('preview_result', NULL);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Renders a preview result as a small report block.
   *
   * @param array<string, mixed> $preview
   *   The verbatim planner result returned by the remote preview.
   */
  private function renderPreview(array $preview): array {
    $counts = is_array($preview['counts_by_status'] ?? NULL) ? $preview['counts_by_status'] : [];
    $canApply = !empty($preview['can_apply']);
    $rows = [];
    foreach ($counts as $status => $count) {
      $rows[] = [$status, $count];
    }
    $build = [
      '#type' => 'details',
      '#title' => $this->t('Dispatch preview'),
      '#open' => TRUE,
    ];
    $build['summary'] = [
      '#markup' => '<p>' . ($canApply
        ? $this->t('Target accepts this package. Counts by status below; click <strong>Confirm send</strong> to commit.')
        : '<strong style="color:#c00">' . $this->t('Target REFUSES this package — preflight or validation failed. See findings below.') . '</strong>') . '</p>',
    ];
    if ($rows !== []) {
      $build['counts'] = [
        '#type' => 'table',
        '#header' => [$this->t('Status'), $this->t('Count')],
        '#rows' => $rows,
      ];
    }
    $findings = $preview['preflight']['findings'] ?? [];
    if (is_array($findings) && $findings !== []) {
      $build['findings'] = [
        '#type' => 'table',
        '#header' => [$this->t('Severity'), $this->t('Code'), $this->t('Message')],
        '#rows' => array_map(
          static fn (array $f) => [
            $f['severity'] ?? '?',
            $f['code'] ?? '?',
            $f['message'] ?? '',
          ],
          $findings,
        ),
      ];
    }
    $validationErrors = $preview['validation']['errors'] ?? [];
    if (is_array($validationErrors) && $validationErrors !== []) {
      $build['validation_errors'] = [
        '#markup' => '<p><strong>' . $this->t('Validation errors:') . '</strong></p><ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $validationErrors)) . '</li></ul>',
      ];
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $entityType = (string) $form_state->get('entity_type');
    $uuid = (string) $form_state->get('uuid');
    // Confirm-send (step 2) uses the values stashed when Preview ran;
    // initial Send (step 1) uses whatever's on the form right now.
    $previewDest = (string) $form_state->get('preview_destination_id', '');
    $previewNote = (string) $form_state->get('preview_note', '');
    $previewIncludePendingTrash = $form_state->get('preview_include_pending_trash');
    if ($previewDest !== '') {
      $destinationId = $previewDest;
      $note = $previewNote;
      $includePendingTrash = (bool) $previewIncludePendingTrash;
    }
    else {
      $destinationId = (string) $form_state->getValue('destination_id', '');
      $note = (string) $form_state->getValue('note', '');
      $includePendingTrash = (bool) $form_state->getValue('include_pending_trash', TRUE);
    }

    try {
      $result = $this->dispatcher->dispatch(
        [['entity_type' => $entityType, 'uuid' => $uuid]],
        $destinationId,
        $note !== '' ? $note : NULL,
        includePendingTrash: $includePendingTrash,
      );
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($this->t('Send to remote failed before push: @msg', ['@msg' => $e->getMessage()]));
      return;
    }

    if (!$result->isSuccess()) {
      $this->messenger()->addError($this->t('Push to @dest failed: @error', [
        '@dest' => $destinationId,
        '@error' => $result->error ?? 'unknown',
      ]));
    }
    else {
      $this->messenger()->addStatus($this->t('Dispatched to @dest. Remote job: @job (package @pkg).', [
        '@dest' => $destinationId,
        '@job' => $result->remoteJobUuid,
        '@pkg' => $result->packageUuid,
      ]));
      if ($result->skippedCount > 0) {
        $this->messenger()->addWarning($this->t(
          '@count root(s) were skipped during the build — see dblog for details.',
          ['@count' => $result->skippedCount],
        ));
      }
      if ($result->trashChangeCount > 0) {
        $this->messenger()->addStatus($this->t(
          'Included @count pending Trash or restore change(s). They remain pending until the remote import completes.',
          ['@count' => $result->trashChangeCount],
        ));
      }
    }
    $form_state->setRedirect('content_graph_staging.dispatch_log');
  }

  /**
   * Loads an entity by type + uuid, 404s when missing.
   */
  private function loadEntity(string $entityType, string $uuid): EntityInterface {
    if ($entityType === '' || $uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
      throw new NotFoundHttpException();
    }
    $entity = $this->trashAwareLoader->loadByUuid($entityType, $uuid);
    if (!$entity instanceof EntityInterface) {
      throw new NotFoundHttpException();
    }
    return $entity;
  }

  /**
   * Builds the destination options for the picker.
   *
   * @return array<string, string>
   *   Destination machine name keyed to human label. Protected
   *   destinations are omitted for users lacking the permission.
   */
  private function loadDestinationOptions(): array {
    $storage = $this->entityTypeManager->getStorage('staging_destination');
    $hasProtected = $this->currentUser->hasPermission('dispatch to protected destinations');
    $options = [];
    foreach ($storage->loadMultiple() as $id => $destination) {
      if ($destination->isProtected() && !$hasProtected) {
        continue;
      }
      $label = (string) $destination->label();
      $pending = $this->trashChanges->pendingCount((string) $id);
      if ($pending > 0) {
        $label .= sprintf(' [%d Trash change%s pending]', $pending, $pending === 1 ? '' : 's');
      }
      if ($destination->isProtected()) {
        $label .= ' [PROTECTED]';
      }
      if ($destination->isInsecureAllowed()) {
        $label .= ' [INSECURE]';
      }
      $options[(string) $id] = $label;
    }
    asort($options);
    return $options;
  }

}
