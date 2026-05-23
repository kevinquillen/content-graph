<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Outcome of applying one asset's bytes to the target filesystem.
 */
final readonly class AssetApplyResult {

  /**
   * @param list<string> $warnings
   */
  public function __construct(
    public bool $success,
    public ?string $targetUri = NULL,
    public ?string $errorMessage = NULL,
    public array $warnings = [],
    public bool $bytesWritten = FALSE,
  ) {
  }

  /**
   * @param list<string> $warnings
   */
  public static function success(string $targetUri, array $warnings = [], bool $bytesWritten = FALSE): self {
    return new self(success: TRUE, targetUri: $targetUri, warnings: $warnings, bytesWritten: $bytesWritten);
  }

  /**
   *
   */
  public static function failure(string $errorMessage, array $warnings = []): self {
    return new self(success: FALSE, errorMessage: $errorMessage, warnings: $warnings);
  }

}
