<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Convert;

/**
 * Outcome of converting one Cohesion component instance's
 * `model[<instance_uuid>]` map into a Canvas `inputs` JSON.
 *
 * Tracks three things beyond the produced inputs:
 *
 * - **droppedFields**: Cohesion field UUIDs present in the source
 *   but absent from the mapping. The converter's `--unmapped`
 *   policy (skip / placeholder / error) decides what happens when
 *   this list is non-empty.
 * - **defaultsApplied**: Canvas prop names where the source had no
 *   value and the mapping's `prop_defaults` filled in. Useful for
 *   the integrity verifier (Phase 6.5) to acknowledge that these
 *   inputs are operator-supplied, not source-derived.
 * - **warnings**: any TranslationResult warnings (link-form
 *   deferral, etc.) propagated up from the reference translator.
 *
 * The conversion result is the authoritative record for one
 * instance's per-page integrity score — every field either landed
 * in inputs, was dropped (with reason), or was operator-defaulted.
 */
final readonly class InstanceConversionResult {

  /**
   * @param array<string, mixed> $inputs
   *   The Canvas inputs JSON for this instance, keyed by prop name.
   * @param array<string, string> $droppedFields
   *   Cohesion field UUID → reason (e.g. "no_mapping").
   * @param list<string> $defaultsApplied
   *   Canvas prop names where prop_defaults filled in for missing source data.
   * @param list<string> $warnings
   *   Free-form warnings propagated from the reference translator.
   */
  public function __construct(
    public array $inputs,
    public array $droppedFields = [],
    public array $defaultsApplied = [],
    public array $warnings = [],
  ) {
  }

  /**
   * Returns TRUE when the conversion produced complete data: every
   * source field had a mapping target AND no warnings were raised.
   */
  public function isClean(): bool {
    return $this->droppedFields === [] && $this->warnings === [];
  }

}
