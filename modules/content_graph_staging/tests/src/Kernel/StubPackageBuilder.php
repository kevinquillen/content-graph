<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\Package\ContentPackageBuilderInterface;

/**
 * Test stub for the package builder.
 *
 * Writes a 4-byte placeholder zip so the dispatcher's filesize() call
 * sees a non-zero value, and returns a canned report.
 */
final class StubPackageBuilder implements ContentPackageBuilderInterface {

  /**
   * The skipped-root records returned by the next build() call.
   *
   * @var list<array{entity_type: string, uuid: string, reason: string}>
   */
  private array $nextSkipped = [];

  /**
   * The warnings returned by the next build() call.
   *
   * @var list<string>
   */
  private array $nextWarnings = [];

  /**
   * The exception thrown by the next build() call.
   *
   * @var \Throwable|null
   */
  private ?\Throwable $nextException = NULL;

  /**
   * Arms the skipped-root records returned by the next build() call.
   *
   * @param list<array{entity_type: string, uuid: string, reason: string}> $skipped
   *   The skipped-root records to return.
   */
  public function setNextSkipped(array $skipped): void {
    $this->nextSkipped = $skipped;
  }

  /**
   * Arms the warnings returned by the next build() call.
   *
   * @param list<string> $warnings
   *   The warning messages to return.
   */
  public function setNextWarnings(array $warnings): void {
    $this->nextWarnings = $warnings;
  }

  /**
   * Arms the builder to throw on the next build() call.
   *
   * Lets tests exercise the dispatcher's build-failure catch path
   * without needing a real package-builder service in the container.
   */
  public function setNextException(\Throwable $e): void {
    $this->nextException = $e;
  }

  /**
   * {@inheritdoc}
   */
  public function build(
    array $roots,
    string $outputPath,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array {
    if ($this->nextException !== NULL) {
      $e = $this->nextException;
      $this->nextException = NULL;
      // Write the placeholder file first so we can verify the
      // dispatcher's catch path also cleans it up. The real
      // ContentPackageBuilder writes incrementally before throwing
      // too — partial files on disk are a realistic failure shape.
      file_put_contents($outputPath, "PK\x03\x04");
      throw $e;
    }
    file_put_contents($outputPath, "PK\x03\x04");
    $skipped = $this->nextSkipped;
    $warnings = $this->nextWarnings;
    $this->nextSkipped = [];
    $this->nextWarnings = [];
    return [
      'package_uuid' => 'pkg-uuid-stub',
      'output_path' => $outputPath,
      'counts' => ['entities' => count($roots), 'edges' => 0, 'assets' => 0],
      'warnings' => $warnings,
      'skipped' => $skipped,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function preview(array $roots, ?string $operatorUuid = NULL, array $options = []): array {
    return ['manifest' => [], 'report' => []];
  }

  /**
   * {@inheritdoc}
   */
  public function buildBulk(
    string $outputPath,
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array {
    return $this->build([], $outputPath, $operatorUuid, $options, $progress);
  }

  /**
   * {@inheritdoc}
   */
  public function previewBulk(?array $entityTypes = NULL, ?string $operatorUuid = NULL, array $options = []): array {
    return ['manifest' => [], 'report' => []];
  }

  /**
   * {@inheritdoc}
   */
  public function buildChunked(
    string $outputDir,
    int $chunkSize,
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array {
    return ['chunks' => []];
  }

}
