<?php

declare(strict_types=1);

namespace Drupal\content_graph_media\Plugin\ContentGraphProvider;

use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides media graph support.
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
