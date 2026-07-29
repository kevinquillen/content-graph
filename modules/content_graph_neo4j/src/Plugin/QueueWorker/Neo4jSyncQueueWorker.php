<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j\Plugin\QueueWorker;

use Drupal\content_graph_neo4j\Neo4jSyncInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes deferred Neo4j sync jobs when sync_mode is `queued`.
 *
 * Items shape: ['op' => 'sync'|'delete', 'entity_type' => string,
 * 'uuid' => string].
 *
 * Catches \Throwable per item so a Neo4j hiccup doesn't poison the
 * queue — the failed item logs but is consumed, and the next cron
 * tick continues. Drift is reconciled by `drush content-graph:neo4j-sync`.
 */
#[QueueWorker(
  id: 'content_graph_neo4j_sync',
  title: new \Drupal\Core\StringTranslation\TranslatableMarkup('Content Graph: Neo4j sync'),
  cron: ['time' => 30],
)]
final class Neo4jSyncQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    private readonly Neo4jSyncInterface $sync,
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
      $container->get(Neo4jSyncInterface::class),
      $container->get('logger.channel.content_graph_neo4j'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || !isset($data['op'], $data['entity_type'], $data['uuid'])) {
      $this->logger->warning('Skipping malformed Neo4j sync queue item: @data', ['@data' => print_r($data, TRUE)]);
      return;
    }
    $type = (string) $data['entity_type'];
    $uuid = (string) $data['uuid'];
    try {
      match ($data['op']) {
        'sync' => $this->sync->syncEntity($type, $uuid),
        'delete' => $this->sync->deleteEntity($type, $uuid),
        default => $this->logger->warning('Unknown Neo4j sync op: @op', ['@op' => $data['op']]),
      };
    }
    catch (\Throwable $e) {
      $this->logger->error('Neo4j sync failed for @type:@uuid — @msg', [
        '@type' => $type,
        '@uuid' => $uuid,
        '@msg' => $e->getMessage(),
      ]);
    }
  }

}
