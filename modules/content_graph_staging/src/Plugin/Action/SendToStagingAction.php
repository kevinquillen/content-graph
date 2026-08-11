<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Plugin\Action;

use Drupal\content_graph\SelectionStore;
use Drupal\views_bulk_operations\Action\ViewsBulkOperationsActionBase;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bulk "send to a remote destination" action.
 *
 * Collects a selection and hands it to a confirmation form; it does not
 * dispatch. Which destination to send to is asked there, and asking there
 * is what keeps this to one action.
 *
 * The alternative was to bake the destination into the plugin, one action
 * per destination per entity type, because core's bulk form executes
 * immediately with no inline configuration step. That reading was
 * incomplete: `confirm_form_route_name` is core's supported hand-off from
 * a bulk selection to a form, and core's own DeleteAction works exactly
 * this way — stash the selection, redirect, let the form do the work. So
 * there is one action per entity type and no destination dimension at all.
 *
 * One action *per entity type* is unavoidable: core's BulkForm filters
 * offered actions by `$action->getType() == $entity_type`, so a single
 * action cannot serve two listings. The existing promotion action was
 * already derived this way, so sending a deletion now costs exactly what
 * sending anything else costs.
 *
 * Views Bulk Operations honours `confirm_form_route_name` too, and
 * redirects to the same form with the selection in its own tempstore. Both
 * surfaces therefore end up in one place, which is why this no longer
 * offers a configuration form of its own.
 *
 * It extends VBO's action base rather than core's for one specific
 * reason: VBO *removes* any action declaring `confirm_form_route_name`
 * unless it implements ViewsBulkOperationsActionInterface, on the grounds
 * that core sometimes abuses that key to bolt a configuration form onto an
 * action. Extending core's base made this plugin vanish from VBO
 * altogether — from the View UI's action list, and from any view already
 * referencing it, which then failed to load the plugin at all.
 */
#[Action(
  id: 'content_graph_staging_send',
  label: new TranslatableMarkup('Send to a remote destination'),
  action_label: new TranslatableMarkup('Send to a remote destination'),
  confirm_form_route_name: 'content_graph_staging.send_selection',
  deriver: \Drupal\content_graph_staging\Plugin\Action\Derivative\SendToStagingDeriver::class,
)]
final class SendToStagingAction extends ViewsBulkOperationsActionBase implements ContainerFactoryPluginInterface {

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
      $container->get('content_graph_staging.selection_store'),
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
   * dispatch happens.
   *
   * The signature follows VBO's base exactly, objects in and a result
   * string per object out. Narrowing it to `: void` is a fatal
   * incompatibility rather than a warning, and one that only appears
   * once this module is enabled.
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
        $results[] = (string) $this->t('Queued for dispatch');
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
    $result = AccessResult::allowedIfHasPermission($account, 'send content graph to staging');

    // The permission says who may dispatch; the entity says what. Without
    // this the action offers itself on every row and the refusal arrives
    // from the dispatcher instead, as an exception naming a uuid.
    //
    // `view` because that is the operation the dispatcher enforces on
    // every root, and agreeing with it is the point: an action that
    // appears for a row it cannot send is worse than one that is absent.
    //
    // Worth knowing on the trash listing specifically. Trash forbids
    // `view` on a trashed entity unless the account holds `view deleted
    // entities`, so that permission is a real prerequisite for promoting
    // a deletion — `access trash` alone lets an operator see the listing
    // but not dispatch from it. Enforced here so the action is simply not
    // offered, rather than failing at push.
    if ($object instanceof EntityInterface) {
      $result = $result->andIf($object->access('view', $account, TRUE));
    }

    return $return_as_object ? $result : $result->isAllowed();
  }

}
