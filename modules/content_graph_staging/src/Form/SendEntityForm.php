<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One-entity Send to Staging form.
 *
 * Reached from the per-entity operation link. Shows the destination
 * picker + note field; on submit, dispatches the single entity
 * through StagingDispatcher.
 */
final class SendEntityForm extends FormBase {

  public function __construct(
    private readonly StagingDispatcherInterface $dispatcher,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly \Drupal\Core\Session\AccountInterface $currentUser,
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
      '#markup' => '<p>' . $this->t('Send <strong>@label</strong> (@type) and its closure to a staging destination.', [
        '@label' => $entity->label(),
        '@type' => $entity->getEntityTypeId(),
      ]) . '</p>',
    ];

    if ($destinations === []) {
      $form['no_destinations'] = [
        '#markup' => '<p>' . $this->t('No staging destinations are configured. <a href=":url">Add one</a> first.', [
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

    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Send'),
        '#button_type' => 'primary',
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
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $entityType = (string) $form_state->get('entity_type');
    $uuid = (string) $form_state->get('uuid');
    $destinationId = (string) $form_state->getValue('destination_id', '');
    $note = (string) $form_state->getValue('note', '');

    try {
      $result = $this->dispatcher->dispatch(
        [['entity_type' => $entityType, 'uuid' => $uuid]],
        $destinationId,
        $note !== '' ? $note : NULL,
      );
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($this->t('Send to staging failed before push: @msg', ['@msg' => $e->getMessage()]));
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
   * Loads an entity by type + uuid, 404s when missing.
   */
  private function loadEntity(string $entityType, string $uuid): \Drupal\Core\Entity\EntityInterface {
    if ($entityType === '' || $uuid === '' || !$this->entityTypeManager->hasDefinition($entityType)) {
      throw new NotFoundHttpException();
    }
    $storage = $this->entityTypeManager->getStorage($entityType);
    $matches = $storage->loadByProperties(['uuid' => $uuid]);
    $entity = $matches !== [] ? reset($matches) : NULL;
    if (!$entity instanceof \Drupal\Core\Entity\EntityInterface) {
      throw new NotFoundHttpException();
    }
    return $entity;
  }

  /**
   * @return array<string, string>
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
