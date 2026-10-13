<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the indexer populates content_graph_entity.document.
 *
 * The column carries the normalized + redacted entity payload as JSON
 * so consumers can fetch entity bodies straight from the projection
 * table without going through Drupal's entity API. Same shape as the
 * ArangoDB submodule's document body, which lets a single parsing
 * pipeline work against either backend.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphIndexerDocumentColumnTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Indexing a node populates the document column.
   *
   * The content_graph_entity.document column receives the expected
   * shape: top-level metadata plus a fields block, as valid JSON.
   */
  public function testNodeDocumentIsPopulated(): void {
    $author = User::create(['name' => 'doc author', 'status' => 1]);
    $author->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Document column smoke test',
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $node->save();

    $this->container->get('content_graph.indexer')->indexEntity($node);

    $row = $this->container->get('database')
      ->select('content_graph_entity', 'e')
      ->fields('e', ['document'])
      ->condition('entity_type', 'node')
      ->condition('uuid', $node->uuid())
      ->execute()
      ->fetchAssoc();

    $this->assertIsArray($row, 'projection row exists for the indexed node.');
    $this->assertNotEmpty($row['document'], 'document column is populated.');

    $decoded = json_decode($row['document'], TRUE);
    $this->assertIsArray($decoded, 'document column is valid JSON.');
    $this->assertSame('node', $decoded['entityType']);
    $this->assertSame($node->uuid(), $decoded['uuid']);
    $this->assertSame('article', $decoded['bundle']);
    $this->assertSame('Document column smoke test', $decoded['label']);
    $this->assertArrayHasKey('fields', $decoded);
    $this->assertSame('Document column smoke test', $decoded['fields']['title']['values'][0]['value']);
    $this->assertSame('string', $decoded['fields']['title']['type']);
  }

  /**
   * User documents have sensitive fields stripped from the body.
   *
   * The SensitiveFieldRedactor must run before the JSON is stored.
   */
  public function testUserDocumentStripsPasswordField(): void {
    $user = User::create([
      'name' => 'secret-holder',
      'mail' => 'secret@example.test',
      'status' => 1,
    ]);
    $user->setPassword('super-sensitive-plaintext');
    $user->save();

    $this->container->get('content_graph.indexer')->indexEntity($user);

    $document = $this->container->get('database')
      ->select('content_graph_entity', 'e')
      ->fields('e', ['document'])
      ->condition('entity_type', 'user')
      ->condition('uuid', $user->uuid())
      ->execute()
      ->fetchField();

    $this->assertNotEmpty($document);
    $decoded = json_decode($document, TRUE);
    // The pass field is on the redactor's default denylist; whichever
    // shape it lands as inside the fields block must not contain the
    // plaintext value.
    $serialized = json_encode($decoded['fields'] ?? []);
    $this->assertStringNotContainsString('super-sensitive-plaintext', $serialized);
    $this->assertStringNotContainsString($user->getPassword() ?? 'NEVER_HASHED', $serialized);
  }


  /**
   * The column is declared as the database's native JSON type.
   */
  public function testDocumentColumnIsNativeJson(): void {
    $connection = $this->container->get('database');
    $expected = match ($connection->databaseType()) {
      'mysql' => $connection->isMariaDb() ? 'longtext' : 'json',
      'pgsql' => 'jsonb',
      default => 'json',
    };

    $this->assertSame($expected, DocumentColumnType::of($connection));
  }

  /**
   * A NUL character in content does not reach the stored document.
   *
   * PostgreSQL's jsonb rejects the \u0000 escape json_encode() writes for
   * it, so one stray NUL would stop the entity being indexed there. The
   * hash is computed before the document is built and must not change.
   */
  public function testNulCharactersAreStrippedFromTheDocument(): void {
    $node = Node::create(['type' => 'article', 'title' => "before\0after", 'status' => 1]);
    $node->save();
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($node);
    $row = $this->row($node->uuid());

    $this->assertStringNotContainsString('\u0000', $row['document']);
    $decoded = json_decode($row['document'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('beforeafter', $decoded['label']);
    $this->assertSame('beforeafter', $decoded['fields']['title']['values'][0]['value']);
    $this->assertSame($decoded['contentHash'], $row['content_hash']);

    $clean = Node::create(['type' => 'article', 'title' => 'beforeafter', 'status' => 1]);
    $clean->save();
    $indexer->indexEntity($clean);
    $this->assertNotSame($row['content_hash'], $this->row($clean->uuid())['content_hash'], 'The hash still sees the original title.');
  }

  /**
   * Returns the projection row for a node.
   */
  private function row(string $uuid): array {
    return $this->container->get('database')
      ->select('content_graph_entity', 'e')
      ->fields('e', ['document', 'content_hash'])
      ->condition('entity_type', 'node')
      ->condition('uuid', $uuid)
      ->execute()
      ->fetchAssoc();
  }

}
