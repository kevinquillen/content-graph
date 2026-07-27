<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Query;

use Drupal\content_graph\Query\CommonTableExpressionQuery;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel-level execution tests for the recursive Common Table
 * Expression builder.
 *
 * The unit suite already pins the assembled SQL string verbatim;
 * these tests confirm the assembled SQL is actually valid against
 * a real database (SQLite by default in kernel tests, which
 * supports recursive Common Table Expressions since 3.8.3 — the
 * same syntax MySQL 8+/MariaDB 10.2+ accept).
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class CommonTableExpressionQueryKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph'];

  /**
   * Connection used by the assembled queries.
   */
  private \Drupal\Core\Database\Connection $connection;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->connection = $this->container->get('database');

    // Use a transient hierarchy table to keep the test free of
    // content_graph schema specifics. Recursive Common Table
    // Expressions are evaluated identically against any table. Use
    // the Schema API rather than raw CREATE TABLE so Drupal's test
    // table-name prefix is respected and the table is isolated to
    // this test class.
    $schema = $this->connection->schema();
    if ($schema->tableExists('cg_test_tree')) {
      $schema->dropTable('cg_test_tree');
    }
    $schema->createTable('cg_test_tree', [
      'description' => 'Transient hierarchy table for the recursive Common Table Expression kernel tests.',
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'parent_id' => ['type' => 'int', 'not null' => FALSE],
        'label' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->connection->insert('cg_test_tree')->fields(['id', 'parent_id', 'label']);
    $rows = [
      [1, NULL, 'root'],
      [2, 1, 'child-a'],
      [3, 1, 'child-b'],
      [4, 2, 'grandchild-a1'],
      [5, 2, 'grandchild-a2'],
      [6, 3, 'grandchild-b1'],
    ];
    foreach ($rows as [$id, $parent, $label]) {
      $this->connection->insert('cg_test_tree')
        ->fields(['id' => $id, 'parent_id' => $parent, 'label' => $label])
        ->execute();
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->connection) && $this->connection->schema()->tableExists('cg_test_tree')) {
      $this->connection->schema()->dropTable('cg_test_tree');
    }
    parent::tearDown();
  }

  /**
   * Single recursive Common Table Expression descends from a root,
   * returning every descendant up to a depth cap.
   */
  public function testRecursiveDescendantsWalk(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('descendants')
      ->columns('id', 'label', 'depth')
      ->anchor(
        'SELECT id, label, 0 AS depth FROM {cg_test_tree} WHERE id = :root',
        [':root' => 1],
      )
      ->recursive(
        'SELECT t.id, t.label, d.depth + 1 FROM {cg_test_tree} t INNER JOIN descendants d ON t.parent_id = d.id WHERE d.depth < :max_depth',
        [':max_depth' => 5],
      );
    $query->select('SELECT id, label, depth FROM descendants ORDER BY depth, id');

    $rows = $query->execute($this->connection);

    $this->assertSame(
      [
        ['id' => 1, 'label' => 'root', 'depth' => 0],
        ['id' => 2, 'label' => 'child-a', 'depth' => 1],
        ['id' => 3, 'label' => 'child-b', 'depth' => 1],
        ['id' => 4, 'label' => 'grandchild-a1', 'depth' => 2],
        ['id' => 5, 'label' => 'grandchild-a2', 'depth' => 2],
        ['id' => 6, 'label' => 'grandchild-b1', 'depth' => 2],
      ],
      array_map(
        static fn (array $row) => [
          'id' => (int) $row['id'],
          'label' => $row['label'],
          'depth' => (int) $row['depth'],
        ],
        $rows,
      ),
    );
  }

  /**
   * Depth cap is honored — bumping the placeholder restricts the
   * walk without rebuilding the SQL.
   */
  public function testDepthLimitIsRespected(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('descendants')
      ->columns('id', 'depth')
      ->anchor(
        'SELECT id, 0 AS depth FROM {cg_test_tree} WHERE id = :root',
        [':root' => 1],
      )
      ->recursive(
        'SELECT t.id, d.depth + 1 FROM {cg_test_tree} t INNER JOIN descendants d ON t.parent_id = d.id WHERE d.depth < :max_depth',
        [':max_depth' => 0],
      );
    $query->select('SELECT id FROM descendants ORDER BY id');

    $rows = $query->execute($this->connection);
    $this->assertSame([['id' => 1]], array_map(
      static fn ($row) => ['id' => (int) $row['id']],
      $rows,
    ));
  }

  /**
   * Two Common Table Expressions can coexist in the same query.
   * Demonstrates: one expression walks ancestors, one walks
   * descendants, the SELECT combines them.
   */
  public function testTwoCoexistingExpressions(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('descendants')
      ->columns('id')
      ->anchor('SELECT id FROM {cg_test_tree} WHERE id = :root', [':root' => 2])
      ->recursive('SELECT t.id FROM {cg_test_tree} t JOIN descendants d ON t.parent_id = d.id');
    $query
      ->commonTableExpression('ancestors')
      ->columns('id', 'parent_id')
      ->anchor(
        'SELECT id, parent_id FROM {cg_test_tree} WHERE id = :root',
        [':root' => 2],
      )
      // Climb the tree: each step joins on parent_id of the current row.
      // Terminates when parent_id IS NULL (no matching parent row).
      ->recursive('SELECT t.id, t.parent_id FROM {cg_test_tree} t JOIN ancestors a ON t.id = a.parent_id');
    $query->select(
      "SELECT id FROM descendants UNION SELECT id FROM ancestors ORDER BY id",
    );

    $rows = $query->execute($this->connection);
    $ids = array_map(static fn ($row) => (int) $row['id'], $rows);
    // descendants of 2: 2, 4, 5; ancestors of 2: 2, 1.
    sort($ids);
    $this->assertSame([1, 2, 4, 5], $ids);
  }

  /**
   * Non-recursive expressions also work — useful for ergonomic
   * sub-query naming without dragging in the WITH RECURSIVE machinery.
   */
  public function testNonRecursiveExpressionExecutes(): void {
    $query = new CommonTableExpressionQuery();
    $query
      ->commonTableExpression('roots')
      ->anchor('SELECT id, label FROM {cg_test_tree} WHERE parent_id IS NULL');
    $query->select('SELECT id, label FROM roots ORDER BY id');

    $rows = $query->execute($this->connection);
    $this->assertSame(
      [['id' => 1, 'label' => 'root']],
      array_map(
        static fn ($row) => ['id' => (int) $row['id'], 'label' => $row['label']],
        $rows,
      ),
    );

    $this->assertStringStartsWith('WITH', $query->toSql());
    $this->assertStringNotContainsString('RECURSIVE', $query->toSql());
  }

}
