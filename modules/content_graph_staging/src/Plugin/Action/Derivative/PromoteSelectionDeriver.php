<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Plugin\Action\Derivative;

use Drupal\Core\Action\Plugin\Action\Derivative\EntityActionDeriverBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;

/**
 * Yields one Build promotion package action per content entity type.
 *
 * Drupal's Views bulk form requires an exact `type` match between the
 * action's plugin definition and the entity type of the view, so one
 * derivative per applicable type is what makes the action appear on
 * /admin/content, the media library, the term overview and the trash
 * listing alike.
 *
 * Content entities only, and only those with uuids: config ships via
 * drush cim rather than through this pipeline, and the packager
 * identifies roots by uuid.
 */
final class PromoteSelectionDeriver extends EntityActionDeriverBase {

  /**
   * {@inheritdoc}
   */
  protected function isApplicable(EntityTypeInterface $entity_type): bool {
    return $entity_type->entityClassImplements(ContentEntityInterface::class)
      && $entity_type->hasKey('uuid');
  }

}
