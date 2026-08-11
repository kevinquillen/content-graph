<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Plugin\Action;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\content_graph\SelectionStore;
use Drupal\views_bulk_operations\Action\ViewsBulkOperationsActionBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds a promotion package from content selected in a view.
 *
 * The zip is not built here. A bulk form cannot stream a file back and
 * cannot ask for build options, so the selection is stored and the
 * operator is redirected to a confirm form, where the package is
 * assembled under batch and offered as a download.
 *
 * It extends VBO's action base rather than core's for the same reason
 * SendToStagingAction does: VBO removes any action declaring
 * `confirm_form_route_name` unless it implements
 * ViewsBulkOperationsActionInterface, so a core-based action vanishes
 * from the View UI's action list and from any view already using it.
 */
#[Action(
  id: 'content_graph_staging_promote',
  label: new TranslatableMarkup('Build a promotion package'),
  action_label: new TranslatableMarkup('Build a promotion package'),
  confirm_form_route_name: 'content_graph_staging.promote_selection',
  deriver: \Drupal\content_graph_staging\Plugin\Action\Derivative\PromoteSelectionDeriver::class,
)]
final class PromoteSelectionAction extends ViewsBulkOperationsActionBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected SelectionStore $selectionStore,
    protected AccountInterface $currentUser,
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
      $container->get('content_graph_staging.promote_selection_store'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute($entity = NULL): string {
    return $entity instanceof EntityInterface
      ? current($this->executeMultiple([$entity])) ?: ''
      : '';
  }

  /**
   * {@inheritdoc}
   *
   * Stores the selection rather than acting on it. Core's BulkForm calls
   * this and then redirects to the confirm form, which is where the
   * package is built.
   *
   * The signature follows VBO's base exactly, objects in and a result
   * string per object out. Narrowing it to `: void` is a fatal
   * incompatibility rather than a warning, and one that only appears
   * once the module is enabled.
   */
  public function executeMultiple(array $objects): array {
    $roots = [];
    $results = [];
    foreach ($objects as $entity) {
      if ($entity instanceof EntityInterface && $entity->uuid() !== NULL) {
        $roots[] = [
          'entity_type' => $entity->getEntityTypeId(),
          'uuid' => (string) $entity->uuid(),
        ];
        $results[] = (string) $this->t('Queued for packaging');
      }
    }
    $this->selectionStore->set($roots);
    return $results;
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $account ??= $this->currentUser;
    $result = AccessResult::allowedIfHasPermission($account, 'export content graph packages');

    // The permission says who may export; the entity says what. Without
    // this the action offers itself on every row and the refusal would
    // arrive later, from the builder, naming a uuid.
    //
    // `view` is the operation the packager enforces on every root, so
    // agreeing with it here is the point. This is also what makes the
    // action behave on the trash listing: Trash forbids `view` on a
    // trashed entity unless the account holds `view deleted entities`,
    // so without that permission the action is simply not offered
    // rather than failing once the build starts.
    if ($object instanceof EntityInterface) {
      $result = $result->andIf($object->access('view', $account, TRUE));
    }

    return $return_as_object ? $result : $result->isAllowed();
  }

}
