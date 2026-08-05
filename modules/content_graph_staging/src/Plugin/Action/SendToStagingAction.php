<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Plugin\Action;

use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\content_graph_staging\Trash\TrashChangeTracker;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Action\ConfigurableActionBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bulk "Send to Staging" action.
 *
 * Bundles every selected node into a single content_graph package
 * (closure-traversal handled by ContentPackageBuilder), pushes it via
 * StagingDispatcher to the selected destination, then surfaces the
 * remote job_uuid as a message linking to the destination's status.
 *
 * Configurable: the editor picks the destination + adds an optional
 * note in the bulk form's configuration step.
 */
#[Action(
  id: 'content_graph_staging_send',
  label: new TranslatableMarkup('Send to a remote destination'),
  action_label: new TranslatableMarkup('Send to a remote destination'),
  deriver: \Drupal\content_graph_staging\Plugin\Action\Derivative\SendToStagingDeriver::class,
)]
final class SendToStagingAction extends ConfigurableActionBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected StagingDispatcherInterface $dispatcher,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected MessengerInterface $messengerService,
    protected TrashChangeTracker $trashChanges,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(StagingDispatcherInterface::class),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('messenger'),
      $container->get(TrashChangeTracker::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'destination_id' => '',
      'note' => '',
      'include_pending_trash' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $destinations = $this->loadDestinationOptions();
    if ($destinations === []) {
      $form['_no_destinations'] = [
        '#markup' => '<p>' . $this->t('No remote destinations are configured. <a href=":url">Add one</a> before using this action.', [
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
      '#default_value' => $this->configuration['destination_id'] ?? '',
    ];
    $form['note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Note'),
      '#description' => $this->t('Optional note shown in the remote import job listing. Max 512 chars.'),
      '#default_value' => $this->configuration['note'] ?? '',
      '#maxlength' => 512,
      '#rows' => 2,
    ];
    $form['include_pending_trash'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include pending Trash changes'),
      '#description' => $this->t('Adds content trashed or restored since the selected destination last completed a dispatch containing Trash changes.'),
      '#default_value' => (bool) ($this->configuration['include_pending_trash'] ?? TRUE),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['destination_id'] = (string) $form_state->getValue('destination_id', '');
    $this->configuration['note'] = (string) $form_state->getValue('note', '');
    $this->configuration['include_pending_trash'] = (bool) $form_state->getValue('include_pending_trash', TRUE);
  }

  /**
   * {@inheritdoc}
   *
   * Default execute() shape — called per-entity by executeMultiple()'s
   * fallback loop. We override executeMultiple() to dispatch the whole
   * selection in one package, so this path is only reached when the
   * action runs against a single entity outside views' bulk form (e.g.
   * Rules, Drush). For consistency we still bundle through the same
   * dispatch path.
   */
  public function execute(?EntityInterface $entity = NULL): void {
    if ($entity === NULL) {
      return;
    }
    $this->executeMultiple([$entity]);
  }

  /**
   * {@inheritdoc}
   */
  public function executeMultiple(array $entities): void {
    $destinationId = (string) ($this->configuration['destination_id'] ?? '');
    if ($destinationId === '') {
      $this->messengerService->addError($this->t('Send to remote: no destination selected; aborting.'));
      return;
    }
    $roots = [];
    foreach ($entities as $entity) {
      if ($entity instanceof EntityInterface) {
        $roots[] = [
          'entity_type' => $entity->getEntityTypeId(),
          'uuid' => (string) $entity->uuid(),
        ];
      }
    }
    if ($roots === []) {
      $this->messengerService->addWarning($this->t('Send to remote: no valid entities in the selection.'));
      return;
    }

    try {
      $result = $this->dispatcher->dispatch(
        $roots,
        $destinationId,
        $this->configuration['note'] !== '' ? $this->configuration['note'] : NULL,
        includePendingTrash: (bool) ($this->configuration['include_pending_trash'] ?? TRUE),
      );
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messengerService->addError($this->t('Send to remote failed before push: @msg', ['@msg' => $e->getMessage()]));
      return;
    }

    if (!$result->isSuccess()) {
      $this->messengerService->addError($this->t('Send to remote: push failed (@count item(s)). Error: @error', [
        '@count' => count($roots),
        '@error' => $result->error ?? 'unknown',
      ]));
      return;
    }
    $this->messengerService->addStatus($this->t(
      'Dispatched @count item(s) to @dest. Remote job: @job (package @pkg).',
      [
        '@count' => count($roots),
        '@dest' => $destinationId,
        '@job' => $result->remoteJobUuid,
        '@pkg' => $result->packageUuid,
      ],
    ));
    if ($result->skippedCount > 0) {
      $this->messengerService->addWarning($this->t(
        '@count root(s) were skipped during the build and did not ship — see dblog for details.',
        ['@count' => $result->skippedCount],
      ));
    }
    if ($result->trashChangeCount > 0) {
      $this->messengerService->addStatus($this->t(
        'Included @count pending Trash or restore change(s). They remain pending until the remote import completes.',
        ['@count' => $result->trashChangeCount],
      ));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $account ??= $this->currentUser;
    $access = $account->hasPermission('send content graph to staging');
    return $return_as_object ? AccessResult::allowedIf($access) : $access;
  }

  /**
   * Loads destination options keyed by id → label.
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
      // Hide destinations the user can't actually dispatch to — picking
      // them would just fail at submit time, which is a worse UX than
      // not seeing the option at all. Operators with both permissions
      // see everything.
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
