<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\GraphDatabaseInterface;

/**
 * Default import log backed by the content_graph_import_log table.
 */
final readonly class ImportLog implements ImportLogInterface {

  public function __construct(
    private GraphDatabaseInterface $graphDatabase,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getLastImportedHash(string $entityType, string $uuid): ?string {
    $rows = $this->graphDatabase->rows('content_graph_import_log', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = reset($rows);
    if ($row === FALSE) {
      return NULL;
    }
    return isset($row['imported_hash']) ? (string) $row['imported_hash'] : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function record(
    string $entityType,
    string $uuid,
    string $importedHash,
    string $packageUuid,
    ?string $operatorUuid,
    string $status,
    int $importedAt,
  ): void {
    $this->graphDatabase->upsert(
      'content_graph_import_log',
      ['entity_type' => $entityType, 'uuid' => $uuid],
      [
        'entity_type' => $entityType,
        'uuid' => $uuid,
        'imported_hash' => $importedHash,
        'package_uuid' => $packageUuid,
        'operator_uuid' => $operatorUuid,
        'status' => $status,
        'imported_at' => $importedAt,
      ],
    );
  }

}
