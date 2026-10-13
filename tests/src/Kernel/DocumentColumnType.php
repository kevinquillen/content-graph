<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\Core\Database\Connection;

/**
 * Reads the declared type of content_graph_entity.document.
 *
 * Schema API has no portable way to ask what a column is, so each driver
 * is asked in its own terms. SQLite answers through its schema
 * introspection, which maps the declared type back to a Schema API type.
 */
final class DocumentColumnType {

  /**
   * Returns the column's type, lowercased, as the database reports it.
   */
  public static function of(Connection $connection): string {
    $table = $connection->getPrefix() . 'content_graph_entity';

    $type = match ($connection->databaseType()) {
      'mysql' => $connection->query(
        'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
        [':table' => $table, ':column' => 'document'],
      )->fetchField(),
      'pgsql' => $connection->query(
        'SELECT udt_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :table AND column_name = :column',
        [':table' => $table, ':column' => 'document'],
      )->fetchField(),
      default => self::introspected($connection),
    };

    return strtolower((string) $type);
  }

  /**
   * Returns the Schema API type SQLite's introspection reports.
   */
  private static function introspected(Connection $connection): string {
    $schema = $connection->schema();
    $introspect = new \ReflectionMethod($schema, 'introspectSchema');

    return (string) ($introspect->invoke($schema, 'content_graph_entity')['fields']['document']['type'] ?? '');
  }

}
