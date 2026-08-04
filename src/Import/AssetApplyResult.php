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
   * @param string|null $replacedBackupPath
   *   Real path holding the bytes this write displaced, set when it
   *   replaced an existing file. Rollback restores from it; without it a
   *   rollback deleted the newly written file and left nothing at all,
   *   which is worse than the state the import began in.
   */
  public function __construct(
    public bool $success,
    public ?string $targetUri = NULL,
    public ?string $errorMessage = NULL,
    public array $warnings = [],
    public bool $bytesWritten = FALSE,
    public ?string $replacedBackupPath = NULL,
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
   * @param string|null $replacedBackupPath
   *   Real path holding the bytes this write displaced, when it replaced
   *   an existing file. Rollback restores from it.
   */
  public static function success(
    string $targetUri,
    array $warnings = [],
    bool $bytesWritten = FALSE,
    ?string $replacedBackupPath = NULL,
  ): self {
    return new self(
      success: TRUE,
      targetUri: $targetUri,
      warnings: $warnings,
      bytesWritten: $bytesWritten,
      replacedBackupPath: $replacedBackupPath,
    );
  }

  /**
   * Builds a failed result.
   */
  public static function failure(string $errorMessage, array $warnings = []): self {
    return new self(success: FALSE, errorMessage: $errorMessage, warnings: $warnings);
  }

}
