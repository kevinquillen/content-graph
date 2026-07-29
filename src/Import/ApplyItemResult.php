<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Result of applying a single plan item.
 */
final readonly class ApplyItemResult {

  /**
   * Constructs an ApplyItemResult.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $uuid
   *   The entity UUID.
   * @param \Drupal\content_graph\Import\PlanItemStatus $status
   *   The plan item status this result corresponds to.
   * @param bool $success
   *   Whether the item was applied successfully.
   * @param string|null $entityId
   *   The resulting entity ID, or NULL when none was created.
   * @param string|null $errorMessage
   *   The error message when the item failed, or NULL on success.
   * @param list<string> $warnings
   *   Warnings collected while applying the item.
   */
  public function __construct(
    public string $entityType,
    public string $uuid,
    public PlanItemStatus $status,
    public bool $success,
    public ?string $entityId = NULL,
    public ?string $errorMessage = NULL,
    public array $warnings = [],
  ) {
  }

  /**
   * Returns the result as an associative array.
   */
  public function toArray(): array {
    return [
      'entity_type' => $this->entityType,
      'uuid' => $this->uuid,
      'status' => $this->status->value,
      'success' => $this->success,
      'entity_id' => $this->entityId,
      'error' => $this->errorMessage,
      'warnings' => $this->warnings,
    ];
  }

}
