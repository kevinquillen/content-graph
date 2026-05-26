<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides graph stubs for config entities required by content.
 */
#[ContentGraphProvider(
  id: 'config_entity',
  label: new TranslatableMarkup('Config entity provider'),
  priority: -200,
)]
final class ConfigEntityProvider extends PluginBase implements ContentGraphProviderInterface {

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    return $entity instanceof ConfigEntityInterface;
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(EntityInterface $entity): array {
    return [
      'config_name' => $entity instanceof ConfigEntityInterface ? $entity->getConfigDependencyName() : NULL,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function discoverEdges(EntityInterface $entity): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * Config entities are intentionally never packaged: content_graph promotes
   * content, CMI promotes config. Returning an empty array signals the
   * package builder to skip this entity entirely.
   */
  public function serializeForPackage(EntityInterface $entity): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * Config entities aren't packaged, so the question of what fields
   * contribute to the hash doesn't matter much — but returning NULL
   * keeps the contract clean and lets the indexer fall back to its
   * default "all fields" behavior if a config entity ever does land
   * in the projection.
   */
  public function hashableFields(EntityInterface $entity): ?array {
    return NULL;
  }

}
