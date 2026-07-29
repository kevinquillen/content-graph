<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Plugin\Action\Derivative;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Action\Plugin\Action\Derivative\EntityActionDeriverBase;
use Drupal\Core\Entity\EntityTypeInterface;

/**
 * Yields one Send to Staging action per content entity type.
 *
 * Drupal's Views bulk-form requires an exact `type` match between the
 * action's plugin definition and the entity type of the view. To
 * make Send to Staging appear on /admin/content (node), media library
 * (media), the taxonomy term overview (taxonomy_term), etc., we
 * declare a derivative per applicable entity type.
 *
 * Filter to content entities only — config entities ship via drush
 * cim, not this pipeline.
 */
final class SendToStagingDeriver extends EntityActionDeriverBase {

  /**
   * {@inheritdoc}
   */
  protected function isApplicable(EntityTypeInterface $entity_type): bool {
    // Content entities only, and they must support uuids — the
    // dispatcher matches roots by uuid.
    return $entity_type->entityClassImplements(ContentEntityInterface::class)
      && $entity_type->hasKey('uuid');
  }

}
