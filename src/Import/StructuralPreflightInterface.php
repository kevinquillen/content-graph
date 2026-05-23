<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Verifies a package's structural requirements against the target site.
 *
 * Runs after PackageValidator (which checks package integrity) and before
 * the planner emits per-entity actions. Failures here mean the target
 * cannot accept this package and the import should abort — but every
 * failure is collected so the operator sees the full remediation list
 * in one run.
 */
interface StructuralPreflightInterface {

  /**
   * Checks a `requires` block against the target site.
   *
   * @param array{modules: list<string>, bundles: list<array>, fields: list<array>} $requires
   *   The manifest's requires block.
   *
   * @return array{
   *   passed: bool,
   *   findings: list<array{code: string, message: string}>,
   *   }
   *   `passed` is FALSE if any finding has a blocking code
   *   (missing_module, missing_bundle, missing_field, field_type_mismatch).
   */
  public function check(array $requires): array;

}
