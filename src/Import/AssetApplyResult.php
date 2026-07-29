<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

/**
 * Outcome of applying one asset's bytes to the target filesystem.
 */
final readonly class AssetApplyResult {

  /**
   * Constructs an AssetApplyResult.
   *
   * @param bool $success
   *   Whether the asset bytes were applied successfully.
   * @param string|null $targetUri
   *   The destination URI the bytes were written to, or NULL on failure.
   * @param string|null $errorMessage
   *   The error message when the apply failed, or NULL on success.
   * @param list<string> $warnings
   *   Warnings collected while applying the asset.
   * @param bool $bytesWritten
   *   Whether new bytes were actually written to the target.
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
   * Builds a successful result.
   *
   * @param string $targetUri
   *   The destination URI the bytes were written to.
   * @param list<string> $warnings
   *   Warnings collected while applying the asset.
   * @param bool $bytesWritten
   *   Whether new bytes were actually written to the target.
   */
  public static function success(string $targetUri, array $warnings = [], bool $bytesWritten = FALSE): self {
    return new self(success: TRUE, targetUri: $targetUri, warnings: $warnings, bytesWritten: $bytesWritten);
  }

  /**
   * Builds a failed result.
   */
  public static function failure(string $errorMessage, array $warnings = []): self {
    return new self(success: FALSE, errorMessage: $errorMessage, warnings: $warnings);
  }

}
