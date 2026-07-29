<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb\Plugin\QueueWorker;

use Drupal\content_graph_arangodb\ArangoDbSyncInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes deferred ArangoDB sync jobs when sync_mode is `queued`.
 *
 * Item shape:
 * ['op' => 'sync'|'delete', 'entity_type' => string, 'uuid' => string].
 *
 * Catches \Throwable per item so a transient ArangoDB error doesn't
 * poison the queue — the failed item logs but is consumed; the next
 * cron tick continues. Drift is reconciled via the bulk sync command.
 */
#[QueueWorker(
  id: 'content_graph_arangodb_sync',
  title: new TranslatableMarkup('Content Graph: ArangoDB sync'),
  cron: ['time' => 30],
)]
final class ArangoDbSyncQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    private readonly ArangoDbSyncInterface $sync,
    private readonly LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(ArangoDbSyncInterface::class),
      $container->get('logger.channel.content_graph_arangodb'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || !isset($data['op'], $data['entity_type'], $data['uuid'])) {
      $this->logger->warning('Skipping malformed ArangoDB sync queue item: @data', ['@data' => print_r($data, TRUE)]);
      return;
    }
    $type = (string) $data['entity_type'];
    $uuid = (string) $data['uuid'];
    try {
      match ($data['op']) {
        'sync' => $this->sync->syncEntity($type, $uuid),
        'delete' => $this->sync->deleteEntity($type, $uuid),
        default => $this->logger->warning('Unknown ArangoDB sync op: @op', ['@op' => $data['op']]),
      };
    }
    catch (\Throwable $e) {
      $this->logger->error('ArangoDB sync failed for @type:@uuid — @msg', [
        '@type' => $type,
        '@uuid' => $uuid,
        '@msg' => $e->getMessage(),
      ]);
    }
  }

}
