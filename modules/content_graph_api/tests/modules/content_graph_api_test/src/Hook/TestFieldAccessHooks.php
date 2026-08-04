<?php

declare(strict_types=1);

namespace Drupal\content_graph_api_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;

/**
 * Denies two named fields so field-level filtering can be exercised.
 *
 * Core offers no content field that is restricted out of the box, and
 * field_permissions is contrib, so a test hook is the only way to produce
 * a viewable entity carrying an unreadable field.
 *
 * Both denials are gated on a permission rather than returned flatly, so
 * the resulting access result carries a `user.permissions` cache context.
 * That is what lets a test assert the response varies on the same thing
 * the decision did, which is the whole point of collecting cacheability
 * from access results instead of declaring contexts by hand.
 */
final class TestFieldAccessHooks {

  /**
   * Machine name of the restricted plain field.
   */
  public const SECRET_FIELD = 'field_secret';

  /**
   * Machine name of the restricted reference field.
   *
   * Separate from the plain one because a reference field is filtered on
   * a different path: its values are edges, not part of the field payload.
   */
  public const SECRET_REFERENCE_FIELD = 'field_secret_ref';

  /**
   * Machine name of the field readable only by the entity's owner.
   *
   * Models field_permissions' "private" mode, which grants field access by
   * authorship rather than by role. That is the shape that forces a `user`
   * cache context instead of `user.permissions`, so a response carrying it
   * can only be cached per user. Worth pinning, because it is the case
   * where the caching story degrades and it must degrade automatically
   * rather than silently over-share.
   */
  public const OWNER_ONLY_FIELD = 'field_owner_only';

  /**
   * Permission that lifts both permission-gated denials.
   */
  public const PERMISSION = 'view content graph secret fields';

  /**
   * Denies view access to the restricted fields.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(
    string $operation,
    FieldDefinitionInterface $fieldDefinition,
    AccountInterface $account,
    ?FieldItemListInterface $items = NULL,
  ): AccessResultInterface {
    if ($operation !== 'view') {
      return AccessResult::neutral();
    }
    $name = $fieldDefinition->getName();

    if ($name === self::OWNER_ONLY_FIELD) {
      $entity = $items?->getEntity();
      $owner = $entity !== NULL && method_exists($entity, 'getOwnerId') ? (int) $entity->getOwnerId() : NULL;
      return AccessResult::forbiddenIf($owner !== (int) $account->id())->cachePerUser();
    }

    if (in_array($name, [self::SECRET_FIELD, self::SECRET_REFERENCE_FIELD], TRUE)) {
      return AccessResult::forbiddenIf(!$account->hasPermission(self::PERMISSION))
        ->cachePerPermissions();
    }

    return AccessResult::neutral();
  }

}
