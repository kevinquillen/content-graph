<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Outcome of applying a single entity from an import plan.
 */
final readonly class EntityApplierResult {

  /**
   * Constructs an EntityApplierResult.
   *
   * @param bool $success
   *   Whether the entity was applied successfully.
   * @param string|null $entityId
   *   The resulting entity ID, or NULL when none was created.
   * @param string|null $errorMessage
   *   The error message when the apply failed, or NULL on success.
   * @param list<string> $warnings
   *   Warnings collected while applying the entity.
   */
  public function __construct(
    public bool $success,
    public ?string $entityId = NULL,
    public ?string $errorMessage = NULL,
    public array $warnings = [],
  ) {
  }

  /**
   * Builds a failed result.
   */
  public static function failure(string $errorMessage, array $warnings = []): self {
    return new self(success: FALSE, errorMessage: $errorMessage, warnings: $warnings);
  }

  /**
   * Builds a successful result.
   */
  public static function success(?string $entityId, array $warnings = []): self {
    return new self(success: TRUE, entityId: $entityId, warnings: $warnings);
  }

}
