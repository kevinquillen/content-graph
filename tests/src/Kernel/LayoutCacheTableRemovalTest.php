<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the update dropping the old layout cache table is safe to run.
 *
 * The table backed the removed graph visualizer. Sites that had it lose
 * it; sites that never created it, or run the update twice, must not
 * fail.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class LayoutCacheTableRemovalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'system'];

  /**
   * The table is dropped, and a second run finds nothing to do.
   */
  public function testUpdateDropsTheTableAndIsRepeatable(): void {
    $schema = $this->container->get('database')->schema();
    $schema->createTable('content_graph_layout_cache', [
      'fields' => [
        'layout_hash' => ['type' => 'char', 'length' => 64, 'not null' => TRUE],
        'positions' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
      ],
      'primary key' => ['layout_hash'],
    ]);
    $this->container->get('module_handler')->loadInclude('content_graph', 'install');

    content_graph_update_10006();
    $this->assertFalse($schema->tableExists('content_graph_layout_cache'));

    content_graph_update_10006();
    $this->assertFalse($schema->tableExists('content_graph_layout_cache'));
  }

  /**
   * A fresh install no longer creates the table.
   */
  public function testSchemaNoLongerDeclaresTheTable(): void {
    $this->container->get('module_handler')->loadInclude('content_graph', 'install');

    $this->assertArrayNotHasKey('content_graph_layout_cache', content_graph_schema());
  }

}
