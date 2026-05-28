<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\QueueWorker;

use Drupal\content_graph\Import\Async\ImportJobConsumerInterface;
use Drupal\content_graph\Import\Async\QueueApiImportJobDispatcher;
use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drupal Queue API worker for async import messages.
 *
 * Drupal's `drush queue:run content_graph_import` invokes
 * processItem() for each pending queue item. This class is
 * deliberately a 3-line shim: deserialize the queue payload back
 * into a typed message, hand off to the shared consumer service.
 * All real work lives in ImportJobConsumer so the eventual Symfony
 * Messenger migration replaces THIS plugin (a few lines) without
 * touching the consume-side business logic.
 *
 * The plugin ID matches the dispatcher's queue name so the
 * QueueWorker plugin discovery wires up automatically — the
 * dispatcher publishes to queue X, the worker consumes from queue X.
 *
 * processItem() does NOT swallow exceptions: when the consumer
 * surfaces one, Drupal's queue runner sees it and decides whether
 * to retry the item. The consumer itself already catches apply
 * exceptions and marks the job failed in the store, so a thrown
 * exception from here is reserved for transport-level problems
 * (malformed payload, container resolution failure).
 *
 * @see \Drupal\content_graph\Import\Async\ImportJobConsumer
 * @see \Drupal\content_graph\Import\Async\QueueApiImportJobDispatcher
 */
#[QueueWorker(
  id: 'content_graph_import',
  title: new TranslatableMarkup('Content Graph async import worker'),
)]
class ContentGraphImportQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly ImportJobConsumerInterface $consumer,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('content_graph.import.async.job_consumer'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $message = ImportPackageReceivedMessage::fromQueuePayload($data);
    $this->consumer->consume($message);
  }

  /**
   * Returns the queue name this worker consumes from.
   *
   * Kept in sync with the dispatcher via the shared constant so a
   * rename in one place doesn't silently desync them.
   */
  public static function queueName(): string {
    return QueueApiImportJobDispatcher::QUEUE_NAME;
  }

}
