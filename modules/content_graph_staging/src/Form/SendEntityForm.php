<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\Core\Entity\EntityInterface;
use Drupal\content_graph\TrashAwareLoader;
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
    try {
      $preview = $this->dispatcher->preview(
        [['entity_type' => $entityType, 'uuid' => $uuid]],
        $destinationId,
      );
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($this->t('Preview failed: @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    $form_state->set('preview_result', $preview);
    $form_state->set('preview_destination_id', $destinationId);
    $form_state->set('preview_note', $note);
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
   * The field-level conflicts in a preview, flattened for a table.
   *
   * The destination computes these while planning and has no use for them
   * there — the person who needs them is here, deciding whether to push.
   * This is what makes "check before sending" answerable without going to
   * read the target's import log.
   *
   * @param array<string, mixed> $preview
   *   The verbatim planner result returned by the remote preview.
   *
   * @return list<array<int, mixed>>
   *   Table rows, one per conflicting field.
   */
  private function conflictRows(array $preview): array {
    $rows = [];

    foreach ($preview['items'] ?? [] as $item) {
      if (($item['status'] ?? '') !== 'conflict') {
        continue;
      }

      $diff = $item['detail']['diff'] ?? [];

      foreach (is_array($diff) ? $diff : [] as $entry) {
        // Only the fields that caused the conflict. A changed timestamp
        // differs on every comparison, and listing it here would bury the
        // difference the operator is being asked to decide about.
        if (empty($entry['affects_hash'])) {
          continue;
        }

        $rows[] = [
          ($item['entity_type'] ?? '?') . ':' . substr((string) ($item['uuid'] ?? ''), 0, 8),
          (string) ($entry['field'] ?? '?'),
          !empty($entry['redacted']) ? $this->t('(redacted)') : (string) ($entry['packaged'] ?? '—'),
          !empty($entry['redacted']) ? $this->t('(redacted)') : (string) ($entry['target'] ?? '—'),
        ];
      }
    }

    return $rows;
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
    $conflicts = $this->conflictRows($preview);

    if ($conflicts !== []) {
      $build['conflicts_heading'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The destination has been edited since it last imported this content. Sending would overwrite the values on the right.'),
      ];
      $build['conflicts'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Entity'),
          $this->t('Field'),
          $this->t('Sending'),
          $this->t('Already there'),
        ],
        '#rows' => $conflicts,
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
    if ($previewDest !== '') {
      $destinationId = $previewDest;
      $note = $previewNote;
    }
    else {
      $destinationId = (string) $form_state->getValue('destination_id', '');
      $note = (string) $form_state->getValue('note', '');
    }

    try {
      $result = $this->dispatcher->dispatch(
        [['entity_type' => $entityType, 'uuid' => $uuid]],
        $destinationId,
        $note !== '' ? $note : NULL,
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
    }
    $form_state->setRedirect('content_graph_staging.dispatch_log');
  }

  /**
   * Loads an entity by type + uuid, 404s when missing or not viewable.
   */
  private function loadEntity(string $entityType, string $uuid): EntityInterface {
    if ($entityType === '' || $uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
      throw new NotFoundHttpException();
    }
    $entity = $this->trashAwareLoader->loadByUuid($entityType, $uuid);

    // The route takes any type and UUID, and the form prints the label, so
    // an entity the sender cannot view is answered exactly like a missing
    // one. The dispatcher refuses it on submit anyway; this keeps the label
    // and the fact that it exists off the page.
    if (!$entity instanceof EntityInterface || !$entity->access('view', $this->currentUser)) {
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
