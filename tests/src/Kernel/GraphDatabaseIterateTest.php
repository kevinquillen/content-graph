<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests GraphDatabase::iterate() pagination.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphDatabaseIterateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
  }

  /**
   * Iterating across multiple pages must yield every row exactly once.
   */
  public function testYieldsEveryRowAcrossPages(): void {
    $database = $this->container->get(GraphDatabaseInterface::class);
    for ($i = 0; $i < 25; $i++) {
      $database->upsert(
        'content_graph_entity',
        ['entity_type' => 'node', 'uuid' => sprintf('uuid-%02d', $i)],
        [
          'entity_type' => 'node',
          'uuid' => sprintf('uuid-%02d', $i),
          'drupal_id' => (string) ($i + 1),
          'bundle' => 'article',
          'langcode' => 'en',
          'label' => sprintf('row %02d', $i),
          'content_hash' => str_repeat('0', 64),
          'deleted' => 0,
          'created_at' => 0,
          'updated_at' => 0,
        ],
      );
    }

    $uuids = [];
    foreach ($database->iterate('content_graph_entity', [], ['uuid' => 'ASC'], pageSize: 10) as $row) {
      $uuids[] = $row['uuid'];
    }

    $this->assertCount(25, $uuids, 'Iterator must yield exactly the inserted rows.');
    $this->assertSame($uuids, array_unique($uuids), 'No row may be yielded more than once.');
    $expected = array_map(static fn (int $i): string => sprintf('uuid-%02d', $i), range(0, 24));
    $this->assertSame($expected, $uuids, 'Order must match the explicit ASC sort.');
  }

  /**
   * Empty tables yield nothing without throwing.
   */
  public function testEmptyTableYieldsNothing(): void {
    $database = $this->container->get(GraphDatabaseInterface::class);
    $rows = iterator_to_array($database->iterate('content_graph_entity'));
    $this->assertSame([], $rows);
  }

  /**
   * Conditions must restrict yielded rows.
   */
  public function testConditionsFilterYieldedRows(): void {
    $database = $this->container->get(GraphDatabaseInterface::class);
    $database->upsert(
      'content_graph_entity',
      ['entity_type' => 'node', 'uuid' => 'a'],
      [
        'entity_type' => 'node',
        'uuid' => 'a',
        'drupal_id' => '1',
        'bundle' => 'article',
        'langcode' => 'en',
        'label' => 'A',
        'content_hash' => str_repeat('0', 64),
        'deleted' => 0,
        'created_at' => 0,
        'updated_at' => 0,
      ],
    );
    $database->upsert(
      'content_graph_entity',
      ['entity_type' => 'media', 'uuid' => 'b'],
      [
        'entity_type' => 'media',
        'uuid' => 'b',
        'drupal_id' => '1',
        'bundle' => 'image',
        'langcode' => 'en',
        'label' => 'B',
        'content_hash' => str_repeat('0', 64),
        'deleted' => 0,
        'created_at' => 0,
        'updated_at' => 0,
      ],
    );

    $rows = iterator_to_array($database->iterate(
      'content_graph_entity',
      conditions: ['entity_type' => 'node'],
      order: ['uuid' => 'ASC'],
      pageSize: 5,
    ));
    $this->assertCount(1, $rows);
    $this->assertSame('a', $rows[0]['uuid']);
  }

}
