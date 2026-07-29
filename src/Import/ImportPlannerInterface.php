<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Produces a dry-run plan describing what an import would do.
 *
 * Read-only: never writes to the target, never modifies the package.
 * The applier is a separate service that takes an ImportPlan as input
 * and refuses to run if canApply() is FALSE.
 */
interface ImportPlannerInterface {

  /**
   * Builds an import plan from a package file on disk.
   *
   * @param string $packagePath
   *   Absolute filesystem path to the package zip.
   *
   * @return \Drupal\content_graph\Import\ImportPlan
   *   The computed import plan.
   */
  public function plan(string $packagePath): ImportPlan;

}
