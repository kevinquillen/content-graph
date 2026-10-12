<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph\TrashBridge;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\content_graph\SelectionStore;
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

  /**
   * How many selected items to name before truncating.
   */
  private const MAX_LISTED = 50;

  public function __construct(
    protected SelectionStore $selectionStore,
    protected StagingDispatcherInterface $dispatcher,
    protected AccountInterface $account,
    protected TrashAwareLoader $loader,
    protected TrashBridge $trash,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph_staging.selection_store'),
      $container->get(StagingDispatcherInterface::class),
      $container->get('current_user'),
      $container->get(TrashAwareLoader::class),
      $container->get(TrashBridge::class),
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
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->formatPlural(
        count($roots),
        'Sending 1 item, plus everything it references.',
        'Sending @count items, plus everything they reference.',
      ),
    ];

    $form['selection'] = $this->selectionList($roots);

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
      $this->selectionStore->clear(
        $this->routeString('view_id'),
        $this->routeString('display_id'),
      );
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
   * The selected entities, by name.
   *
   * A count alone does not let an operator check they selected what they
   * meant to, and this form is the last point before content leaves for
   * another environment.
   *
   * Trashed entities are marked, because that changes what the push does:
   * the same button promotes a deletion for those and content for the rest,
   * and a mixed selection is otherwise indistinguishable from a plain one.
   *
   * Long selections are truncated rather than paginated. Past a certain
   * length the list stops being something anyone reads item by item, and
   * the count above already carries the total.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The pending selection.
   */
  private function selectionList(array $roots): array {
    $entities = $this->loadRoots($roots);

    $unresolved = count($roots) - count($entities);
    $listed = array_slice($entities, 0, self::MAX_LISTED);
    $remaining = count($entities) - count($listed);

    $items = [];

    foreach ($listed as $entity) {
      $label = (string) $entity->label();

      // Two whole strings rather than one with an appended fragment, so
      // each reads as a sentence to a translator.
      //
      // Deletions are marked because it changes what the push does: the
      // same button promotes a deletion for these and content for the
      // rest, and a mixed selection is otherwise indistinguishable from a
      // plain one.
      $arguments = [
        '@label' => $label !== '' ? $label : $entity->uuid(),
        '@type' => $entity->getEntityTypeId(),
      ];

      $items[] = $this->trash->isTrashed($entity)
        ? $this->t('@label (@type) — deleted, will be trashed on the target', $arguments)
        : $this->t('@label (@type)', $arguments);
    }

    if ($remaining > 0) {
      $items[] = $this->formatPlural($remaining, '…and 1 more.', '…and @count more.');
    }

    // Roots that no longer load still travel, and the packager decides what
    // to do with them, so the gap is reported rather than left as a list
    // that silently omits them.
    if ($unresolved > 0) {
      $items[] = $this->formatPlural(
        $unresolved,
        '1 selected item could not be loaded and is not listed.',
        '@count selected items could not be loaded and are not listed.',
      );
    }

    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#empty' => $this->t('Nothing could be loaded from this selection.'),
    ];
  }

  /**
   * Loads the selected entities, trashed ones included.
   *
   * Batched per entity type, and through the trash-aware loader, because a
   * selection made on the trash listing consists entirely of entities an
   * ordinary load cannot see.
   *
   * An entity the operator can no longer view is left out, so it is counted
   * with the ones that failed to load rather than listed by label. The
   * selection is stored and can outlive the access it was made with.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The pending selection.
   *
   * @return list<\Drupal\Core\Entity\EntityInterface>
   *   The entities that resolved, in the order the roots were given.
   */
  private function loadRoots(array $roots): array {
    $byType = [];

    foreach ($roots as $root) {
      $byType[$root['entity_type']][] = $root['uuid'];
    }

    $loaded = [];

    foreach ($byType as $entityTypeId => $uuids) {
      foreach ($this->loader->loadByUuids($entityTypeId, $uuids) as $uuid => $entity) {
        if ($entity->access('view', $this->account)) {
          $loaded[$entityTypeId . ':' . $uuid] = $entity;
        }
      }
    }

    // Reordered to match the selection, so the list reads the way the
    // operator built it rather than the way storage returned it.
    $ordered = [];

    foreach ($roots as $root) {
      $key = $root['entity_type'] . ':' . $root['uuid'];

      if (isset($loaded[$key])) {
        $ordered[] = $loaded[$key];
      }
    }

    return $ordered;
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
