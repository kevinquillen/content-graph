<?php

declare(strict_types=1);

namespace Drupal\content_graph_user\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides user graph support.
 */
#[ContentGraphProvider(
  id: 'user',
  label: new TranslatableMarkup('User provider'),
  priority: 20,
)]
final class UserProvider extends DefaultEntityProvider {

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity->getEntityTypeId() === 'user';
  }

}
