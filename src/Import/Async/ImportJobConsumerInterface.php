<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

use Drupal\content_graph\Messaging\ImportPackageReceivedMessage;

/**
 * Owns the consume-side business logic for one async import job.
 *
 * The queue worker plugin (v1) and the eventual Symfony Messenger
 * handler (future) both route their incoming messages here. Keeping
 * the consume logic in one place means the queue→Messenger migration
 * is a 3-line plugin/handler swap, not a logic rewrite.
 *
 * Lifecycle per message:
 *
 *   load job from store
 *   if not queued → ignore (already claimed or terminal)
 *   else markProcessing (SELECT FOR UPDATE)
 *     if claim fails (returned NULL) → ignore (lost the race)
 *     try { applier.apply with progress callback updating store }
 *     on success → markComplete(report)
 *     on throwable → markFailed(apply_error, partial-report, summary)
 *     always → delete parked zip
 */
interface ImportJobConsumerInterface {

  /**
   * Consumes one import message: claim, apply, terminal-transition.
   *
   * Idempotent: calling twice for the same message either succeeds
   * once and short-circuits once (claim race lost), or short-circuits
   * twice if the job is already terminal. Never double-applies.
   *
   * Failure modes are caught and surfaced via markFailed — this
   * method does NOT throw to its caller. The worker plugin can
   * treat any return as "queue item handled successfully" because
   * the failure semantics live in the job row.
   */
  public function consume(ImportPackageReceivedMessage $message): void;

}
