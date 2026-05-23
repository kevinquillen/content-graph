<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides taxonomy term graph support.
 *
 * Ships in the main module so any site with the optional core taxonomy
 * module enabled gets term indexing automatically — without it the
 * closure walker would skip terms referenced by content entities,
 * leaving exports missing their categorization. Dormant on sites that
 * don't have taxonomy installed: supports() never matches when no
 * taxonomy_term entities exist.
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
