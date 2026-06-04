<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

/**
 * Per-page integrity outcome.
 *
 * Five-state model deliberately avoids a continuous score as the
 * primary signal — operators act on status; the numeric score is
 * decorative. CLEAN / DROPS_PRESENT / ACKNOWLEDGED are all "the
 * data is there"; FAIL means "you need to re-run the migration."
 *
 * State transitions:
 *
 * - CLEAN → ACKNOWLEDGED never. Acknowledgement adds, never
 *   subtracts.
 * - DROPS_PRESENT → ACKNOWLEDGED when every drop has a matching
 *   acknowledgement record (Phase 6.5 chunk B).
 * - DROPS_PRESENT → CLEAN when the mapping is improved and the
 *   drops disappear from the re-walked TreeConversionResult.
 * - FAIL → anything requires re-running the migration first.
 *
 * NOT_MIGRATED is its own state (not FAIL) so the verifier can
 * report "this source has never been migrated" distinctly from
 * "this source was migrated but something is broken about it."
 * Distinction matters for `migrate:status` parity.
 */
enum IntegrityStatus: string {

  case CLEAN = 'clean';
  case DROPS_PRESENT = 'drops_present';
  case ACKNOWLEDGED = 'acknowledged';
  case FAIL = 'fail';
  case NOT_MIGRATED = 'not_migrated';

  /**
   * Returns TRUE when the status represents a passing audit:
   * data is present and either complete or operator-signed-off.
   */
  public function isPassing(): bool {
    return $this === self::CLEAN || $this === self::ACKNOWLEDGED;
  }

}
