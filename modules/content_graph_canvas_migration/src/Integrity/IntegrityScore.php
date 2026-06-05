<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

/**
 * Per-page audit result emitted by the IntegrityVerifier.
 *
 * Carries the actionable status (an `IntegrityStatus` value) plus
 * a list of drops the operator can review and (in chunk B)
 * acknowledge. The numeric `score` is decorative: a simple
 * "100 minus the drop count" heuristic for status badges and
 * tickets. Operators act on `status` + `drops`, not on the
 * number.
 *
 * Source and target uuids are carried so the score is
 * self-describing: a list of IntegrityScore objects from
 * `verifyMany()` can be filtered, sorted, and reported on
 * without separate context.
 */
final readonly class IntegrityScore {

  /**
   * @param string $sourceUuid
   *   The source cohesion_layout UUID this score is about.
   * @param string|null $targetUuid
   *   The target canvas_page UUID. NULL when status is
   *   NOT_MIGRATED or FAIL with no target loaded.
   * @param IntegrityStatus $status
   *   The actionable verdict. Operators triage by this value.
   * @param int $score
   *   Decorative numeric score 0-100. 100 = CLEAN,
   *   max(0, 100 - count(drops)) for DROPS_PRESENT and
   *   ACKNOWLEDGED, 0 for FAIL / NOT_MIGRATED.
   * @param list<DropRecord> $drops
   *   Every dropped value / unmapped instance / warning recorded
   *   during the source re-walk. Empty when status=CLEAN.
   * @param string|null $error
   *   Free-form description when status=FAIL or NOT_MIGRATED.
   *   NULL otherwise.
   */
  public function __construct(
    public string $sourceUuid,
    public ?string $targetUuid,
    public IntegrityStatus $status,
    public int $score,
    public array $drops = [],
    public ?string $error = NULL,
  ) {
  }

  /**
   * Constructs a CLEAN result.
   */
  public static function clean(string $sourceUuid, string $targetUuid): self {
    return new self(
      sourceUuid: $sourceUuid,
      targetUuid: $targetUuid,
      status: IntegrityStatus::CLEAN,
      score: 100,
    );
  }

  /**
   * Constructs a NOT_MIGRATED result.
   */
  public static function notMigrated(string $sourceUuid): self {
    return new self(
      sourceUuid: $sourceUuid,
      targetUuid: NULL,
      status: IntegrityStatus::NOT_MIGRATED,
      score: 0,
      error: 'no_migration_run_for_source',
    );
  }

  /**
   * Constructs a FAIL result with a free-form error.
   */
  public static function fail(string $sourceUuid, ?string $targetUuid, string $error): self {
    return new self(
      sourceUuid: $sourceUuid,
      targetUuid: $targetUuid,
      status: IntegrityStatus::FAIL,
      score: 0,
      error: $error,
    );
  }

  /**
   * Constructs a DROPS_PRESENT or ACKNOWLEDGED result.
   *
   * Status auto-derived: ACKNOWLEDGED when EVERY drop is
   * acknowledged, DROPS_PRESENT otherwise.
   *
   * @param list<DropRecord> $drops
   */
  public static function withDrops(string $sourceUuid, string $targetUuid, array $drops): self {
    if ($drops === []) {
      return self::clean($sourceUuid, $targetUuid);
    }
    $allAcknowledged = TRUE;
    foreach ($drops as $drop) {
      if (!$drop->acknowledged) {
        $allAcknowledged = FALSE;
        break;
      }
    }
    return new self(
      sourceUuid: $sourceUuid,
      targetUuid: $targetUuid,
      status: $allAcknowledged
        ? IntegrityStatus::ACKNOWLEDGED
        : IntegrityStatus::DROPS_PRESENT,
      score: max(0, 100 - count($drops)),
      drops: $drops,
    );
  }

  /**
   * Returns the drops with no acknowledgement yet.
   *
   * @return list<DropRecord>
   */
  public function unacknowledgedDrops(): array {
    return array_values(array_filter($this->drops, static fn (DropRecord $d): bool => !$d->acknowledged));
  }

}
