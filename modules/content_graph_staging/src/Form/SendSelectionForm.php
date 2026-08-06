<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\content_graph_staging\SelectionStore;
use Drupal\content_graph_staging\StagingDestinationInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Asks where a bulk selection should be sent, then sends it.
 *
 * This is the half of the bulk operation a bulk form cannot do. Core's
 * BulkForm and Views Bulk Operations both stop at "these were selected,
 * this action was chosen" and hand off here through
 * `confirm_form_route_name`, which is what keeps the action count to one
 * per entity type instead of one per destination per entity type.
 *
 * Reached from two places and deliberately identical in both: the trash
 * listing, where the selection is deletions, and `/admin/content`, where
 * it is live content. Nothing here distinguishes them, because nothing
 * downstream does either — a deletion is state on an entity that still
 * exists, so it packages and applies through the same path.
 */
final class SendSelectionForm extends FormBase {

  public function __construct(
    protected SelectionStore $selectionStore,
    protected StagingDispatcherInterface $dispatcher,
    protected AccountInterface $account,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(SelectionStore::class),
      $container->get(StagingDispatcherInterface::class),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_staging_send_selection';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $roots = $this->selectionStore->get(
      $this->routeString('view_id'),
      $this->routeString('display_id'),
    );
    if ($roots === []) {
      $form['empty'] = [
        '#markup' => '<p>' . $this->t('Nothing is selected. Choose content from a listing and pick "Send to a remote destination" to get here.') . '</p>',
      ];
      return $form;
    }
    $form_state->set('roots', $roots);

    $destinations = $this->destinationOptions();
    if ($destinations === []) {
      $form['none'] = [
        '#markup' => '<p>' . $this->t('No remote destinations are available to you. <a href=":url">Configure one</a>.', [
          ':url' => Url::fromRoute('entity.staging_destination.collection')->toString(),
        ]) . '</p>',
      ];
      return $form;
    }

    $form['summary'] = [
      '#markup' => '<p>' . $this->formatPlural(
        count($roots),
        'Sending 1 item, plus everything it references.',
        'Sending @count items, plus everything they reference.',
      ) . '</p>',
    ];

    $form['destination_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Destination'),
      '#options' => $destinations,
      '#required' => TRUE,
      // First in the list, which the collection page orders by drag.
      '#default_value' => array_key_first($destinations),
    ];

    $form['note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Note'),
      '#description' => $this->t('Optional, shown in the remote import job listing.'),
      '#maxlength' => 512,
      '#rows' => 2,
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Send'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => $this->cancelUrl(),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $roots = $form_state->get('roots') ?? [];
    $destinationId = (string) $form_state->getValue('destination_id', '');
    $note = trim((string) $form_state->getValue('note', ''));

    try {
      $result = $this->dispatcher->dispatch(
        $roots,
        $destinationId,
        $note !== '' ? $note : NULL,
      );
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($this->t('Send failed before push: @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    finally {
      // Cleared either way. A selection that failed to send is stale the
      // moment the operator is told so, and leaving it would silently
      // attach itself to their next visit.
      $this->selectionStore->clear();
    }

    if (!$result->isSuccess()) {
      $this->messenger()->addError($this->t('Push to @dest failed: @error', [
        '@dest' => $destinationId,
        '@error' => $result->error ?? 'unknown',
      ]));
      return;
    }

    $this->messenger()->addStatus($this->t(
      'Dispatched @count item(s) to @dest. Remote job: @job (package @pkg).',
      [
        '@count' => count($roots),
        '@dest' => $destinationId,
        '@job' => $result->remoteJobUuid,
        '@pkg' => $result->packageUuid,
      ],
    ));
    if ($result->skippedCount > 0) {
      $this->messenger()->addWarning($this->t(
        '@count root(s) were skipped during the build and did not ship — see dblog for details.',
        ['@count' => $result->skippedCount],
      ));
    }
    $form_state->setRedirect('content_graph_staging.dispatch_log');
  }

  /**
   * Destination options, ordered as the collection page orders them.
   *
   * @return array<string, string>
   *   Machine name keyed to label, protected destinations omitted for
   *   accounts that cannot dispatch to them — picking one would only fail
   *   at submit, which is a worse outcome than not offering it.
   */
  private function destinationOptions(): array {
    $destinations = StagingDestination::loadMultiple();
    uasort($destinations, [StagingDestination::class, 'sort']);
    $hasProtected = $this->account->hasPermission('dispatch to protected destinations');

    $options = [];
    foreach ($destinations as $id => $destination) {
      if (!$destination instanceof StagingDestinationInterface) {
        continue;
      }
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
    return $options;
  }

  /**
   * A route parameter as a non-empty string, or NULL.
   *
   * Both view_id and display_id are optional on this route: Views Bulk
   * Operations redirects with them and needs them to locate its tempstore,
   * while core's bulk form on the trash listing redirects with neither.
   */
  private function routeString(string $name): ?string {
    $value = $this->getRouteMatch()->getParameter($name);
    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Where cancelling goes.
   */
  private function cancelUrl(): Url {
    $destination = $this->getRequest()->query->get('destination');
    return is_string($destination) && $destination !== ''
      ? Url::fromUserInput($destination)
      : Url::fromRoute('content_graph_staging.dispatch_log');
  }

}
