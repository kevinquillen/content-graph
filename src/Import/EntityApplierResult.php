<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Outcome of applying a single entity from an import plan.
 */
final readonly class EntityApplierResult {

  /**
   * @param list<string> $warnings
   */
  public function __construct(
    public bool $success,
    public ?string $entityId = NULL,
    public ?string $errorMessage = NULL,
    public array $warnings = [],
  ) {
  }

  /**
   *
   */
  public static function failure(string $errorMessage, array $warnings = []): self {
    return new self(success: FALSE, errorMessage: $errorMessage, warnings: $warnings);
  }

  /**
   *
   */
  public static function success(?string $entityId, array $warnings = []): self {
    return new self(success: TRUE, entityId: $entityId, warnings: $warnings);
  }

}
