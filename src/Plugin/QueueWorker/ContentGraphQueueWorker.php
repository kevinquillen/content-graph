<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\QueueWorker;

use Drupal\content_graph\GraphIndexerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes queued content graph indexing operations.
 */
#[QueueWorker(
    id: 'content_graph_index',
    title: new TranslatableMarkup('Content Graph indexer'),
    cron: ['time' => 60],
)]
final class ContentGraphQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The content graph logger channel.
   */
  private readonly LoggerChannelInterface $logger;

  /**
   * Constructs a content graph queue worker.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The queue worker plugin ID.
   * @param mixed $plugin_definition
   *   The queue worker plugin definition.
   * @param \Drupal\content_graph\GraphIndexerInterface $indexer
   *   The graph indexer.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger channel factory.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly GraphIndexerInterface $indexer,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->logger = $loggerFactory->get('content_graph');
  }

  /**
   * Creates a queue worker instance from the service container.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The Drupal service container.
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The queue worker plugin ID.
   * @param mixed $plugin_definition
   *   The queue worker plugin definition.
   *
   * @return static
   *   The queue worker instance.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
          $configuration,
          $plugin_id,
          $plugin_definition,
          $container->get('content_graph.indexer'),
          $container->get('entity_type.manager'),
          $container->get('logger.factory'),
      );
  }

  /**
   * Processes one queued graph operation.
   *
   * Catches and logs all exceptions so one bad item cannot stop or
   * indefinitely re-queue the worker. The cgr Drush command remains the
   * recovery path for backfilling whatever the queue could not process.
   *
   * @param mixed $data
   *   The queued item payload containing op, entity_type, and uuid keys.
   */
  public function processItem($data): void {
    if (!is_array($data) || empty($data['entity_type']) || empty($data['uuid'])) {
      return;
    }

    try {
      if (($data['op'] ?? 'upsert') === 'delete') {
        $this->indexer->deleteEntity((string) $data['entity_type'], (string) $data['uuid']);
        return;
      }

      $entities = $this->entityTypeManager
        ->getStorage((string) $data['entity_type'])
        ->loadByProperties(['uuid' => (string) $data['uuid']]);
      if ($entity = reset($entities)) {
        $this->indexer->indexEntity($entity);
      }
    }
    catch (\Throwable $exception) {
      $this->logger->error('Queue worker failed for @type @uuid: @message', [
        '@type' => $data['entity_type'],
        '@uuid' => $data['uuid'],
        '@message' => $exception->getMessage(),
      ]);
    }
  }

}
