<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Convert;

/**
 * Resolves the active component_version hash for a Canvas Component
 * config entity.
 *
 * Each component_tree item pins to a specific component_version
 * (xxh64 hash of the Component config's active definition). The
 * converter looks up the value at conversion time so emitted items
 * pin to the version that exists on the target at convert-time —
 * version drift is then a deploy-time concern handled by Phase 6's
 * verifier.
 *
 * Decoupled from the entity manager (which the production impl
 * uses) so TreeConverter is unit-testable against fixture versions
 * without standing up Canvas in a kernel test.
 */
interface ComponentVersionResolverInterface {

  /**
   * Returns the active component_version hash for the given Canvas
   * Component config id, or NULL when the Component doesn't exist
   * (TreeConverter raises a warning and emits the item with a NULL
   * version — Phase 6 catches it).
   */
  public function getActiveVersion(string $canvasComponentId): ?string;

}
