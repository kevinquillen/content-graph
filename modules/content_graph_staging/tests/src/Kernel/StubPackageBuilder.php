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
   * @var list<array{entity_type: string, uuid: string, reason: string}>
   */
  private array $nextSkipped = [];

  /**
   * @var list<string>
   */
  private array $nextWarnings = [];

  /**
   * @param list<array{entity_type: string, uuid: string, reason: string}> $skipped
   */
  public function setNextSkipped(array $skipped): void {
    $this->nextSkipped = $skipped;
  }

  /**
   * @param list<string> $warnings
   */
  public function setNextWarnings(array $warnings): void {
    $this->nextWarnings = $warnings;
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
