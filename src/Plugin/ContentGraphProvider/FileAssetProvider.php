<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides file asset graph support.
 *
 * File entities are a building block: any content with an image or file
 * field depends on them, and the package builder needs file rows to
 * resolve assets/sha256/{hash} blobs at export time. Ships in the main
 * module so it can't be accidentally disabled.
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
