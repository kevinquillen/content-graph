<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Convert;

/**
 * Outcome of converting one source tree (e.g. one cohesion_layout's
 * canvas + model pair) into a flat list of Canvas component_tree items.
 *
 * The TreeConverter produces this; the bulk runner (Phase 5) reads
 * it to populate a canvas_page; the integrity verifier (Phase 6.5)
 * reads its audit trail to compute the per-page integrity score.
 *
 * Three audit dimensions captured beyond the converted items:
 *
 * - **instanceResults**: one InstanceConversionResult per visited
 *   instance, in document order. Carries the dropped-fields list
 *   per instance so the per-page integrity score can sum drops
 *   without re-walking.
 * - **unmappedInstances**: instances the tree walker visited that
 *   had no mapping at all (the source componentId isn't in the
 *   registry). The `--unmapped` policy decides what to do.
 * - **warnings**: free-form tree-level warnings — slot-mapping
 *   misses (dropzone uuid present in source but absent from
 *   mapping), version-resolver failures (target Canvas Component
 *   config missing), etc.
 */
final readonly class TreeConversionResult {

  /**
   * @param list<ComponentTreeItem> $items
   *   Flat list of converted Canvas component_tree items in
   *   document order (root-most first, depth-first within).
   * @param list<InstanceConversionResult> $instanceResults
   *   Per-instance audit results, ordered to match $items.
   * @param list<array{uuid: string, component_id: string, reason: string}> $unmappedInstances
   *   Instances dropped because their source componentId had no
   *   mapping. `reason` always 'no_mapping' for v1; reserved for
   *   future cases like 'mapping_disabled'.
   * @param list<string> $warnings
   *   Tree-level warnings.
   */
  public function __construct(
    public array $items,
    public array $instanceResults,
    public array $unmappedInstances = [],
    public array $warnings = [],
  ) {
  }

  /**
   * Returns TRUE when no instances were unmapped and no warnings
   * were raised — every visited instance produced a tree item.
   */
  public function isClean(): bool {
    return $this->unmappedInstances === [] && $this->warnings === [];
  }

}
