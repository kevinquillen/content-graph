<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Result of applying a single plan item.
 */
final readonly class ApplyItemResult {

  /**
   * @param list<string> $warnings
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
   *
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
