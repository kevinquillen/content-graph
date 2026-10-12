<?php

declare(strict_types=1);

namespace Drupal\content_graph_access_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;

/**
 * Denies view access to two named fields unless a permission is held.
 *
 * Core has no content field that is restricted out of the box, and
 * field_permissions is contrib, so a hook is the only way to produce a
 * viewable entity carrying a field its viewer may not read.
 *
 * There are two fields because a reference field is filtered on a
 * different path from a plain one: its values are edges in the
 * projection, not entries in the field payload.
 */
final class RestrictedFieldAccessHooks {

  /**
   * Machine name of the restricted plain field.
   */
  public const RESTRICTED_FIELD = 'field_restricted';

  /**
   * Machine name of the restricted reference field.
   */
  public const RESTRICTED_REFERENCE_FIELD = 'field_restricted_ref';

  /**
   * Permission that lifts both denials.
   */
  public const PERMISSION = 'view content graph restricted test fields';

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
    $restricted = [self::RESTRICTED_FIELD, self::RESTRICTED_REFERENCE_FIELD];
    if ($operation !== 'view' || !in_array($fieldDefinition->getName(), $restricted, TRUE)) {
      return AccessResult::neutral();
    }

    return AccessResult::forbiddenIf(!$account->hasPermission(self::PERMISSION))->cachePerPermissions();
  }

}
