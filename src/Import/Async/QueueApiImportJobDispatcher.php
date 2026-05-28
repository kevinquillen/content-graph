<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;
use Drupal\Core\Queue\QueueFactory;

/**
 * Drupal-Queue-API implementation of the dispatcher.
 *
 * v1 transport: enqueues the message as a queue item in the named
 * `content_graph_import` queue. The queue worker plugin
 * (Phase 3) picks items up via `drush queue:run content_graph_import`
 * and routes them to ImportJobConsumer for the actual apply.
 *
 * When the future Symfony Messenger glue lands, this class is
 * replaced by a thin MessengerImportJobDispatcher with the same
 * interface — callers don't change. See the queue backend glue layer
 * design in .plan/content-graph-async-import.md.
 */
final readonly class QueueApiImportJobDispatcher implements ImportJobDispatcherInterface {

  /**
   * Stable queue name shared with the consumer-side worker plugin.
   */
  public const QUEUE_NAME = 'content_graph_import';

  public function __construct(
    private QueueFactory $queueFactory,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function dispatch(ImportPackageReceivedMessage $message): void {
    $queue = $this->queueFactory->get(self::QUEUE_NAME, TRUE);
    $queue->createQueue();
    $itemId = $queue->createItem($message->toQueuePayload());
    if ($itemId === FALSE) {
      throw new \RuntimeException(sprintf(
        'Failed to enqueue ImportPackageReceivedMessage for job %s — queue createItem() returned FALSE.',
        $message->jobUuid,
      ));
    }
  }

}
