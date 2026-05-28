<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import\Async;

/**
 * Categories an import job can fail in.
 *
 * Stored as a short string token alongside the full report so admin
 * UIs / Drush output can render a label without parsing the JSON
 * report body. The values are stable contract; renaming them would
 * break dashboards.
 */
enum ImportJobFailureKind: string {

  /**
   * The structural preflight (modules/bundles/fields exist on target)
   * rejected the package before any writes.
   */
  case PreflightFailed = 'preflight_failed';

  /**
   * ImportApplier::apply() threw mid-apply. Report contains the
   * partial state and any rollback outcome.
   */
  case ApplyError = 'apply_error';

  /**
   * Worker tried to process this job more than max_attempts times.
   * The job is parked failed; manual intervention required.
   */
  case AttemptsExhausted = 'attempts_exhausted';

  /**
   * The job sat in "processing" longer than processing_stale_seconds
   * without completing — typically because the worker process crashed
   * mid-apply. Marked by hook_cron, NOT by a worker.
   */
  case StaleProcessing = 'stale_processing';

  /**
   * DELETE /import-job/{uuid} was called on a queued (not yet
   * processing) job.
   */
  case Cancelled = 'cancelled';

}
