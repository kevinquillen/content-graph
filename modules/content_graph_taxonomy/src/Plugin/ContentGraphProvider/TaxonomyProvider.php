<?php

declare(strict_types=1);

namespace Drupal\content_graph_taxonomy\Plugin\ContentGraphProvider;

use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides taxonomy term graph support.
 */
#[ContentGraphProvider(
  id: 'taxonomy',
  label: new TranslatableMarkup('Taxonomy provider'),
  priority: 30,
)]
final class TaxonomyProvider extends DefaultEntityProvider {

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity->getEntityTypeId() === 'taxonomy_term';
  }

}
