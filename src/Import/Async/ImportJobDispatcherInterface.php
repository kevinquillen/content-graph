<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;

/**
 * Hands a typed message off to whatever async transport is configured.
 *
 * The HTTP controller and any future Drush command call dispatch()
 * after writing the job row. The implementation behind this
 * interface decides where the message actually goes — Drupal Queue
 * API today, Symfony Messenger later. Switching transports is a
 * service-class swap; call sites never change.
 *
 * The dispatcher does NOT do work itself. The consumer side (queue
 * worker plugin or message handler) is responsible for picking up
 * the message, loading the job from the store, and running the
 * apply. This split keeps the controller's HTTP boundary thin and
 * the worker's business logic isolated from transport details.
 */
interface ImportJobDispatcherInterface {

  /**
   * Hands the message off to the async transport.
   *
   * Implementations must succeed quickly (the controller is still
   * holding open the HTTP response). Heavy work goes to the
   * consumer side.
   *
   * @throws \RuntimeException
   *   When the transport rejects the message (queue table missing,
   *   message bus unavailable, etc.). Callers treat dispatch failure
   *   as a controller-side error and roll back the job row.
   */
  public function dispatch(ImportPackageReceivedMessage $message): void;

}
