<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Inventory;

use Drupal\content_graph\Inventory\InventoryGeneratorInterface;
use Drupal\Core\Database\Database;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the inventory reads the projection where the graph keeps it.
 *
 * A site can put the graph tables on their own connection, named
 * content_graph in settings.php. The inventory read Drupal's default
 * database regardless, so on such a site every report failed or came back
 * empty. Here the projection exists only on that connection.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class InventoryGraphConnectionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
  ];

  /**
   * The report counts the paragraphs indexed on the graph connection.
   */
  public function testReportReadsTheGraphConnection(): void {
    $this->useSeparateGraphConnection();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system', 'paragraphs']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_paragraphs',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'field_paragraphs'])->save();

    $paragraph = Paragraph::create(['type' => 'text_block']);
    $paragraph->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'Host',
      'status' => 1,
      'field_paragraphs' => [['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()]],
    ]);
    $node->save();
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexKnownRevisions($paragraph);
    $indexer->indexKnownRevisions($node);

    $this->assertFalse($this->container->get('database')->schema()->tableExists('content_graph_entity'), 'Precondition: the default database has no projection.');

    $report = $this->container->get(InventoryGeneratorInterface::class)->generate('paragraphs');

    $this->assertSame([['text_block', 1]], $report->sections[0]->rows);
  }

  /**
   * Declares a content_graph connection and creates the projection on it.
   *
   * It points at the same SQLite file under a different prefix, which
   * SQLite holds as a separately attached database. Declared before
   * anything touches the graph, because GraphDatabase keeps the first
   * connection it resolves.
   */
  private function useSeparateGraphConnection(): void {
    $info = Database::getConnectionInfo('default')['default'];
    $info['prefix'] .= 'graph';
    Database::addConnectionInfo('content_graph', 'default', $info);

    $this->container->get('module_handler')->loadInclude('content_graph', 'install');
    $schema = Database::getConnection('default', 'content_graph')->schema();
    foreach (content_graph_schema() as $table => $definition) {
      $schema->createTable($table, $definition);
    }
  }

}
