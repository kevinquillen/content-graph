<?php

declare(strict_types=1);

namespace Drupal\content_graph_file\Plugin\ContentGraphProvider;

use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides file asset graph support.
 */
#[ContentGraphProvider(
  id: 'file_asset',
  label: new TranslatableMarkup('File asset provider'),
  priority: 50,
)]
final class FileAssetProvider extends DefaultEntityProvider {

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity->getEntityTypeId() === 'file';
  }

}
