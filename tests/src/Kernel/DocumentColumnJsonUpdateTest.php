<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the update that converts the document column to a JSON type.
 *
 * Existing sites hold the column as text. The update must keep every
 * row's payload, clear the empty strings a failed encode used to store
 * (which are not JSON), and be safe to run again.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class DocumentColumnJsonUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * A text column becomes JSON with its payloads intact.
   */
  public function testTextColumnIsConvertedAndKeepsItsRows(): void {
    $this->installSchema('content_graph', ['content_graph_entity']);
    $connection = $this->container->get('database');
    $schema = $connection->schema();
    $schema->dropField('content_graph_entity', 'document');
    $schema->addField('content_graph_entity', 'document', ['type' => 'text', 'size' => 'big']);
    $this->assertNotSame(DocumentColumnType::of($connection), $this->expectedType(), 'Precondition: the column starts as text.');

    $payload = [
      'entityType' => 'node',
      'uuid' => 'kept',
      'fields' => [
        'title' => ['type' => 'string', 'values' => [['value' => 'Kept']]],
      ],
    ];
    $this->insertRow('kept', json_encode($payload, JSON_THROW_ON_ERROR));
    $this->insertRow('empty', '');

    $this->container->get('module_handler')->loadInclude('content_graph', 'install');
    content_graph_update_10007();

    $this->assertSame($this->expectedType(), DocumentColumnType::of($connection));
    $this->assertSame($payload, json_decode($this->document('kept'), TRUE, flags: JSON_THROW_ON_ERROR));
    $this->assertNull($this->document('empty'), 'An empty string is not JSON and is cleared.');

    content_graph_update_10007();
    $this->assertSame($payload, json_decode($this->document('kept'), TRUE, flags: JSON_THROW_ON_ERROR), 'A second run changes nothing.');
  }

  /**
   * Returns the type the column should end up as on this database.
   */
  private function expectedType(): string {
    $connection = $this->container->get('database');

    return match ($connection->databaseType()) {
      'mysql' => $connection->isMariaDb() ? 'longtext' : 'json',
      'pgsql' => 'jsonb',
      default => 'json',
    };
  }

  /**
   * Inserts a projection row holding the given raw document.
   */
  private function insertRow(string $uuid, string $document): void {
    $this->container->get('database')->insert('content_graph_entity')->fields([
      'entity_type' => 'node',
      'uuid' => $uuid,
      'drupal_id' => '1',
      'content_hash' => str_repeat('0', 64),
      'created_at' => 0,
      'updated_at' => 0,
      'document' => $document,
    ])->execute();
  }

  /**
   * Returns a row's raw document.
   */
  private function document(string $uuid): ?string {
    $value = $this->container->get('database')->select('content_graph_entity', 'e')
      ->fields('e', ['document'])
      ->condition('uuid', $uuid)
      ->execute()
      ->fetchField();

    return $value === NULL ? NULL : (string) $value;
  }

}
