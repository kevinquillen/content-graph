<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

/**
 * The four states an async import job can occupy.
 *
 * Stored as the lowercase string value in `content_graph_import_job.status`.
 * The state machine the store enforces:
 *
 *   queued ──► processing ──► completed
 *                          └─► failed
 *
 * Terminal states (completed, failed) are immutable. The store refuses
 * any further transitions out of a terminal state, which protects
 * against a redelivered queue message or a stale worker retrying after
 * its lease expired.
 */
enum ImportJobStatus: string {

  case Queued = 'queued';

  case Processing = 'processing';

  case Completed = 'completed';

  case Failed = 'failed';

  /**
   * TRUE for completed / failed; FALSE for queued / processing.
   *
   * Callers polling status can short-circuit as soon as this is TRUE.
   */
  public function isTerminal(): bool {
    return $this === self::Completed || $this === self::Failed;
  }

}
