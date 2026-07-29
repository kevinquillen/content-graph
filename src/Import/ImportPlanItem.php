<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * One row of an ImportPlan: what would happen to one packaged entity.
 *
 * Identity fields (entity_type + uuid) come from the package. Hash
 * fields are populated when known: packagedHash is always present;
 * targetHash is NULL when no target entity matched. The detail array
 * carries status-specific extras (e.g. expected/actual types for a
 * field_type_mismatch).
 */
final readonly class ImportPlanItem {

  /**
   * Constructs an ImportPlanItem.
   *
   * @param string $entityType
   *   The packaged entity type ID.
   * @param string $uuid
   *   The packaged entity UUID.
   * @param string|null $bundle
   *   The packaged bundle, or NULL for entity types without bundles.
   * @param \Drupal\content_graph\Import\PlanItemStatus $status
   *   The action the applier would take for this entity.
   * @param string|null $packagedHash
   *   Content hash of the packaged entity.
   * @param string|null $targetHash
   *   Content hash of the matched target entity, or NULL when no match.
   * @param string|null $reason
   *   Human-readable explanation for the chosen status.
   * @param array<string, mixed> $detail
   *   Status-specific extra detail.
   */
  public function __construct(
    public string $entityType,
    public string $uuid,
    public ?string $bundle,
    public PlanItemStatus $status,
    public ?string $packagedHash = NULL,
    public ?string $targetHash = NULL,
    public ?string $reason = NULL,
    public array $detail = [],
  ) {
  }

  /**
   * Serializes the item for JSON or table rendering.
   *
   * @return array<string, mixed>
   *   The plan item data keyed by field name.
   */
  public function toArray(): array {
    return [
      'entity_type' => $this->entityType,
      'uuid' => $this->uuid,
      'bundle' => $this->bundle,
      'status' => $this->status->value,
      'packaged_hash' => $this->packagedHash,
      'target_hash' => $this->targetHash,
      'reason' => $this->reason,
      'detail' => $this->detail,
    ];
  }

}
