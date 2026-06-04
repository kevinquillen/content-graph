<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

/**
 * Computes per-page integrity scores for converted content.
 *
 * The verifier re-walks the source `cohesion_layout` via
 * `TreeConverter` (the same converter the Phase 5 migration ran)
 * and compares the result against the target `canvas_page`
 * looked up via Migrate API's map table. Drops, warnings, and
 * unmapped instances surfaced by the re-walk are converted into
 * `DropRecord` value objects.
 *
 * **Re-walk, not persisted-audit.** v1 deliberately does not
 * persist the audit trail from Phase 5's migration run. The
 * verifier re-derives it on demand. Three reasons:
 *
 * 1. Self-correcting: if the operator improves the mapping and
 *    re-runs `migrate:import`, the next `verify` call reflects
 *    the new state automatically. A persisted-audit approach
 *    would need an "invalidate on mapping change" cache layer.
 * 2. No new schema. The acknowledgement table (chunk B) is the
 *    only new persistence surface this phase introduces.
 * 3. Idempotent: same source + same mapping config produces the
 *    same score, regardless of when the verification ran.
 *
 * Trade-off: each verify call is roughly as expensive as the
 * original migration row's process step. Acceptable at the page
 * counts in scope; if a customer site approaches thousands of
 * pages and verify becomes slow, a caching layer can land
 * later without changing the public interface.
 */
interface IntegrityVerifierInterface {

  /**
   * Verifies one source entity's conversion to its target.
   *
   * @param string $sourceUuid
   *   The cohesion_layout UUID to verify.
   *
   * @return IntegrityScore
   *   The audit result. Status carries the actionable verdict;
   *   drops list every detected data-loss event.
   */
  public function verify(string $sourceUuid): IntegrityScore;

  /**
   * Verifies many source entities in one pass.
   *
   * Implementations may optimize (e.g. batch the migration map
   * lookup) but the default is "loop and call verify()."
   *
   * @param list<string> $sourceUuids
   *
   * @return list<IntegrityScore>
   */
  public function verifyMany(array $sourceUuids): array;

}
