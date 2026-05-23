<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides media graph support.
 *
 * Ships in the main module so any site with the optional core media
 * module enabled gets media indexing automatically — without it the
 * closure walker would index host entities but not the media entities
 * they reference, leaving exports unable to reconstruct image-heavy
 * pages. Dormant on sites that don't have media installed: the
 * supports() check is gated on the entity type id, so this plugin
 * never matches anything when no media entities exist.
 */
#[ContentGraphProvider(
  id: 'media',
  label: new TranslatableMarkup('Media provider'),
  priority: 40,
)]
final class MediaProvider extends DefaultEntityProvider {

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity->getEntityTypeId() === 'media';
  }

}
