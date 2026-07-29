<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\Package\PackageReaderInterface;

/**
 * Defines a content-level preflight check.
 *
 * Where StructuralPreflight verifies the manifest's `requires` block
 * (modules/bundles/fields exist on target), content preflights walk
 * the actual entity payloads inside the package to look for content-
 * shaped dependencies that aren't surfaced in the manifest.
 *
 * Submodules implement this interface and tag their service with
 * `content_graph.content_preflight`. The aggregator collects all
 * tagged implementations, runs each one against the package, and
 * merges findings into a single list the planner reports back.
 *
 * Findings have a severity. `error` blocks the apply (joins
 * structural preflight failures in `passed: FALSE`). `warning` is
 * informational — the apply runs but the operator should
 * investigate (e.g. rendering will be broken after import).
 *
 * Each implementation is responsible for inspecting whatever shape
 * of content it cares about — Site Studio walks json_values blobs,
 * Canvas walks component_tree items, etc. The interface stays
 * agnostic; submodules supply the domain knowledge.
 */
interface ContentPreflightInterface {

  /**
   * Runs the check against the package and returns findings.
   *
   * The reader is already open(); the implementation iterates
   * entities via `$reader->iterateEntities()` (cheap because
   * payloads are bounded and the iteration is one-pass).
   *
   * @return list<array{
   *   code: string,
   *   message: string,
   *   severity: 'error'|'warning',
   *   }>
   *   Empty when the check passed cleanly.
   */
  public function check(PackageReaderInterface $reader): array;

}
