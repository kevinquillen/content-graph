<?php

declare(strict_types=1);

namespace Drupal\content_graph;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Default backfill implementation.
 *
 * Clears the provider plugin cache first so a submodule's install
 * registers its provider before the indexer's supports() check fires;
 * without this the indexer would still answer from the pre-install
 * cache and skip every entity.
 */
final class GraphBackfiller implements GraphBackfillerInterface {

  use StringTranslationTrait;

  private const CHUNK_SIZE = 100;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ContentGraphProviderManagerInterface $providerManager,
    private readonly GraphIndexerInterface $indexer,
    private readonly MessengerInterface $messenger,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function backfill(string $entityType): int {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return 0;
    }
    $this->providerManager->clearCachedDefinitions();

    $storage = $this->entityTypeManager->getStorage($entityType);
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $count = 0;
    foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $entity) {
        if ($entity instanceof EntityInterface) {
          $count += $this->indexer->indexKnownRevisions($entity);
        }
      }
      $storage->resetCache();
    }

    if ($count > 0) {
      $this->messenger->addStatus($this->t('Content Graph indexed @count @type entities.', [
        '@count' => $count,
        '@type' => $entityType,
      ]));
    }
    return $count;
  }

}
