<?php

declare(strict_types=1);

namespace Drupal\content_graph_bulk\Form;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\SelectionStore;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph_bulk\PackageBatch;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms a bulk selection and builds its package under batch.
 *
 * Reached from a view's bulk form. The selection itself lives in the
 * tempstore, because a bulk form cannot ask for build options and
 * cannot stream a file back.
 */
final class PromoteSelectionForm extends FormBase {

  public function __construct(
    protected SelectionStore $selectionStore,
    protected TrashAwareLoader $loader,
    protected PackageBatch $packageBatch,
    protected PackageAccessChecker $packageAccess,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph_bulk.selection_store'),
      $container->get(TrashAwareLoader::class),
      $container->get(PackageBatch::class),
      $container->get(PackageAccessChecker::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_bulk_promote_selection';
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
        '#markup' => '<p>' . $this->t('Nothing is selected. Choose content from a listing and pick "Build a promotion package" to get here.') . '</p>',
      ];
      return $form;
    }
    $form_state->set('roots', $roots);

    $form['summary'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->formatPlural(
        count($roots),
        'Packaging 1 item, plus everything it references.',
        'Packaging @count items, plus everything they reference.',
      ),
    ];
    $form['selection'] = $this->selectionList($roots);

    $form['include_private'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include private:// file bytes'),
      '#description' => $this->t('Off by default. Turn on only when the target needs access-controlled assets.'),
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Build package'),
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
    if ($roots === []) {
      $this->messenger()->addError($this->t('Nothing is selected.'));
      return;
    }

    // Checked before the selection is cleared, so a refused operator can
    // go back and narrow it rather than reselect from scratch.
    $includePrivate = (bool) $form_state->getValue('include_private');
    $problems = $this->packageAccess->problems($roots, $this->currentUser(), $includePrivate);
    if ($problems !== []) {
      foreach ($problems as $problem) {
        $this->messenger()->addError($problem);
      }
      return;
    }

    $this->selectionStore->clear(
      $this->routeString('view_id'),
      $this->routeString('display_id'),
    );

    batch_set($this->packageBatch->definition($roots, $includePrivate));
    $form_state->setRedirectUrl($this->cancelUrl());
  }

  /**
   * Lists the chosen content by label.
   *
   * Loaded through the trash-aware loader: a selection made on the trash
   * listing is entirely made of entities an ordinary load cannot see, so
   * without this the confirm screen would show "8 items" above an empty
   * list and give no way to check what was picked.
   *
   * @param list<array{entity_type: string, uuid: string}> $roots
   *   The selected roots.
   */
  private function selectionList(array $roots): array {
    $byType = [];
    foreach ($roots as $root) {
      $byType[$root['entity_type']][] = $root['uuid'];
    }

    $rows = [];
    foreach ($byType as $entityTypeId => $uuids) {
      $entities = $this->loader->loadByUuids($entityTypeId, $uuids);
      foreach ($uuids as $uuid) {
        // Shown like a missing entity when the operator cannot view it. The
        // selection came from an access-filtered listing, but it is stored
        // and can outlive the operator's access to what it names.
        $entity = $entities[$uuid] ?? NULL;
        if ($entity instanceof EntityInterface && !$entity->access('view', $this->currentUser())) {
          $entity = NULL;
        }

        $label = $entity instanceof EntityInterface ? trim((string) $entity->label()) : '';
        if ($entity instanceof EntityInterface && $label === '') {
          $label = sprintf('%s %s', $entityTypeId, (string) $entity->id());
        }
        $rows[] = [
          $label !== '' ? $label : $this->t('not found on this site'),
          $entityTypeId,
          $uuid,
        ];
      }
    }

    return [
      '#type' => 'table',
      '#header' => [$this->t('Content'), $this->t('Type'), $this->t('UUID')],
      '#rows' => $rows,
    ];
  }

  /**
   * A route parameter as a non-empty string, or NULL.
   *
   * Both view_id and display_id are optional on this route: Views Bulk
   * Operations redirects with them and needs them to locate its
   * tempstore, while core's bulk form redirects with neither.
   */
  private function routeString(string $name): ?string {
    $value = $this->getRouteMatch()->getParameter($name);
    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Where cancelling, and the batch, return to.
   */
  private function cancelUrl(): Url {
    $destination = $this->getRequest()->query->get('destination');
    return is_string($destination) && $destination !== ''
      ? Url::fromUserInput($destination)
      : Url::fromRoute('content_graph.promote');
  }

}
