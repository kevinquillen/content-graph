<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Orchestrates writing a packaged closure onto the target site.
 *
 * Refuses to run unless the underlying plan is canApply()=TRUE — every
 * blocking finding must be resolved upstream (config import, package
 * fixup, conflict resolution) before the applier touches state.
 */
interface ImportApplierInterface {

  /**
   * Applies a package end-to-end.
   *
   * @param string $packagePath
   *   Absolute filesystem path to a promotion package zip.
   * @param string|null $operatorUuid
   *   UUID of the user running the apply; recorded on each import_log row.
   * @param callable|null $progress
   *   Optional progress callback (int $processed, int $total, array $row).
   * @param bool $rollbackOnFailure
   *   Whether to roll back applied entities when the apply fails.
   */
  public function apply(
    string $packagePath,
    ?string $operatorUuid = NULL,
    ?callable $progress = NULL,
    bool $rollbackOnFailure = TRUE,
  ): ImportApplyReport;

}
