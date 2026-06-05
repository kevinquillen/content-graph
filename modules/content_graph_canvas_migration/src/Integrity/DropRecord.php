<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

/**
 * One data-loss event captured by the integrity verifier.
 *
 * A DropRecord is **content-addressable**: its `signature` is a
 * stable string derived from the structural properties of the
 * drop (kind + source component id + dropped element id), NOT
 * from the page where the drop was observed. Two pages dropping
 * the same field on the same Cohesion component produce the same
 * signature, so a single operator acknowledgement covers both.
 *
 * This is the design choice in Phase 6.5 chunk A: drops are
 * categorical (a class of data loss) rather than incidental (a
 * specific instance of loss). Operators acknowledge "we know
 * cpt_legacy_block has no Canvas mapping," not "this drop on this
 * page UUID." When acknowledgements arrive in chunk B, the lookup
 * key is the signature.
 *
 * Five kinds tracked in v1:
 *
 * - `unmapped_instance`: source component has no mapping registry
 *   entry; the whole instance was dropped from the target tree.
 * - `descendant_of_unmapped`: instance under an unmapped ancestor;
 *   couldn't be placed in the target tree even though it could
 *   theoretically map. Same root cause as `unmapped_instance` —
 *   fix the ancestor's mapping.
 * - `dropped_field`: a Cohesion form-element value present in the
 *   source `model[]` had no `field_mapping` entry to a Canvas prop.
 * - `tree_warning`: a tree-level warning raised by the converter
 *   (slot-mapping miss; version-resolver failure).
 * - `translator_warning`: a per-value warning from the reference
 *   translator (e.g. deferred internal link reference).
 */
final readonly class DropRecord {

  public const string KIND_UNMAPPED_INSTANCE = 'unmapped_instance';
  public const string KIND_DESCENDANT_OF_UNMAPPED = 'descendant_of_unmapped';
  public const string KIND_DROPPED_FIELD = 'dropped_field';
  public const string KIND_TREE_WARNING = 'tree_warning';
  public const string KIND_TRANSLATOR_WARNING = 'translator_warning';

  public function __construct(
    public string $kind,
    public string $identifier,
    public string $reason,
    public string $signature,
    public bool $acknowledged = FALSE,
  ) {
  }

  /**
   * Derives the stable signature for an unmapped-instance drop.
   *
   * Signature is based on the source componentId — NOT the
   * instance uuid — because every instance of an unmapped
   * componentId fails for the same root cause, and acknowledging
   * the componentId acknowledges every instance of it.
   */
  public static function signatureForUnmappedInstance(string $sourceComponentId): string {
    return self::KIND_UNMAPPED_INSTANCE . ':' . $sourceComponentId;
  }

  /**
   * Derives the stable signature for a descendant-of-unmapped drop.
   *
   * Signature is the descendant's own componentId; an operator who
   * acknowledges the descendant separately can do so even if the
   * ancestor's mapping is later fixed.
   */
  public static function signatureForDescendantOfUnmapped(string $sourceComponentId): string {
    return self::KIND_DESCENDANT_OF_UNMAPPED . ':' . $sourceComponentId;
  }

  /**
   * Derives the stable signature for a dropped-field drop.
   *
   * Two-part key (component id + field uuid) so the same field
   * across instances aggregates, but the same field uuid on a
   * different component is tracked separately.
   */
  public static function signatureForDroppedField(string $sourceComponentId, string $sourceFieldUuid): string {
    return self::KIND_DROPPED_FIELD . ':' . $sourceComponentId . ':' . $sourceFieldUuid;
  }

  /**
   * Derives the signature for a tree-level warning.
   *
   * Tree warnings are free-form strings; we hash the canonicalized
   * text so repeated identical warnings collapse into one signature.
   */
  public static function signatureForTreeWarning(string $warningText): string {
    return self::KIND_TREE_WARNING . ':' . substr(hash('xxh64', $warningText), 0, 16);
  }

  /**
   * Derives the signature for a translator (reference) warning.
   */
  public static function signatureForTranslatorWarning(string $warningText): string {
    return self::KIND_TRANSLATOR_WARNING . ':' . substr(hash('xxh64', $warningText), 0, 16);
  }

  /**
   * Returns a clone with acknowledged = TRUE.
   *
   * Used by the verifier when reconciling drops against the
   * acknowledgement repository (Phase 6.5 chunk B).
   */
  public function withAcknowledgement(): self {
    return new self(
      kind: $this->kind,
      identifier: $this->identifier,
      reason: $this->reason,
      signature: $this->signature,
      acknowledged: TRUE,
    );
  }

}
