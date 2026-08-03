<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_neo4j\Unit;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\content_graph_neo4j\Neo4jSync;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\SummarizedResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for Neo4jSync — mocks the client to verify Cypher is correct.
 *
 * No real Neo4j server is required. The client interface is mocked so
 * the tests can assert which Cypher statements are issued in which
 * order, with which parameters. Validates the contract without needing
 * a live database.
 */
#[Group('content_graph_neo4j')]
final class Neo4jSyncTest extends TestCase {

  /**
   * Mocked Neo4j client that records every run() call.
   */
  private ClientInterface $client;

  /**
   * Mocked graph database used to build query parameters.
   */
  private GraphDatabaseInterface $graphDatabase;

  /**
   * The sync service under test.
   */
  private Neo4jSync $sync;

  /**
   * Captured $client->run() calls in execution order.
   *
   * Lets tests assert which Cypher statements were emitted.
   *
   * @var list<array{cypher: string, params: array}>
   */
  private array $runs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->runs = [];
    $this->client = $this->createMock(ClientInterface::class);
    $this->client->method('run')->willReturnCallback(function (string $cypher, iterable $params = []) {
      $this->runs[] = ['cypher' => $cypher, 'params' => is_array($params) ? $params : iterator_to_array($params)];
      // Laudis's SummarizedResult is final and can't be mock-doubled, so
      // construct a real empty one. Nothing under test in Neo4jSync reads
      // the return value — the contract this assertion suite cares about
      // is which Cypher gets emitted, not what comes back.
      return self::emptyResult();
    });
    $this->graphDatabase = $this->createMock(GraphDatabaseInterface::class);
    // The mirror picks the site default language's row deterministically
    // rather than whichever row the projection returned first.
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getDefaultLanguage')->willReturn($language);

    $this->sync = new Neo4jSync(
      $this->client,
      $this->graphDatabase,
      $this->createMock(LoggerInterface::class),
      $languageManager,
    );
  }

  /**
   * The entity node carries a type label as well as :Entity.
   *
   * Labels are Neo4j's type mechanism, and the Graph Data Science library
   * projects subgraphs by label. With everything under a single :Entity
   * label there is no way to project only nodes and terms for a similarity
   * or community run, which is most of the reason to mirror at all.
   */
  public function testEntityNodeGetsTypeLabel(): void {
    $this->stubProjection('taxonomy_term', 'term-uuid', [
      ['entity_type' => 'taxonomy_term', 'uuid' => 'term-uuid', 'langcode' => 'en', 'label' => 'Grade 12'],
    ]);

    $this->sync->syncEntity('taxonomy_term', 'term-uuid');

    $merges = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (n:Entity'),
    ));
    $this->assertCount(1, $merges);
    $this->assertStringContainsString(
      'SET n:TaxonomyTerm,',
      $merges[0]['cypher'],
      'A snake_case entity type must become a PascalCase label.',
    );
  }

  /**
   * An entity type that is not a machine name contributes no label.
   *
   * Cypher cannot parameterise a label, so the label is interpolated into
   * the statement. Anything not matching a machine name is refused rather
   * than escaped, so nothing unexpected can reach the query.
   */
  public function testNonMachineNameEntityTypeGetsNoLabel(): void {
    $this->stubProjection('bad type', 'x-uuid', [
      ['entity_type' => 'bad type', 'uuid' => 'x-uuid', 'langcode' => 'en'],
    ]);

    $this->sync->syncEntity('bad type', 'x-uuid');

    $merges = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (n:Entity'),
    ));
    $this->assertCount(1, $merges);
    $this->assertStringNotContainsString('SET n:', $merges[0]['cypher']);
    $this->assertStringContainsString('SET n += $props', $merges[0]['cypher']);
  }

  /**
   * A translated entity mirrors its default-language row, deterministically.
   *
   * The projection holds one row per language and :Entity is
   * language-neutral, so taking whichever row came back first made the
   * mirrored label depend on row order.
   */
  public function testTranslatedEntityUsesTheDefaultLanguageRow(): void {
    $this->stubProjection('node', 'node-uuid', [
      ['entity_type' => 'node', 'uuid' => 'node-uuid', 'langcode' => 'fr', 'label' => 'Bonjour'],
      ['entity_type' => 'node', 'uuid' => 'node-uuid', 'langcode' => 'en', 'label' => 'Hello'],
    ]);

    $this->sync->syncEntity('node', 'node-uuid');

    $merges = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (n:Entity'),
    ));
    $this->assertSame('Hello', $merges[0]['params']['props']['label'], 'The en row wins, not row order.');
    $this->assertSame(['en', 'fr'], $merges[0]['params']['props']['langcodes'], 'All languages are listed.');
  }

  /**
   * Helper: stubs the projection to return fixed rows for one entity.
   *
   * @param string $entityType
   *   Entity type to match.
   * @param string $uuid
   *   UUID to match.
   * @param list<array<string, mixed>> $rows
   *   Rows to return for content_graph_entity.
   */
  private function stubProjection(string $entityType, string $uuid, array $rows): void {
    $this->graphDatabase->method('rows')
      ->willReturnCallback(static function (string $table, array $conditions) use ($entityType, $uuid, $rows) {
        if ($table === 'content_graph_entity'
          && ($conditions['entity_type'] ?? '') === $entityType
          && ($conditions['uuid'] ?? '') === $uuid) {
          return $rows;
        }
        return [];
      });
  }

  /**
   * Builds an empty SummarizedResult by reference (constructor wants `&`).
   *
   * SummarizedResult is final and PHPUnit can't double finals, so tests
   * use the real type with empty data. The summary argument is taken by
   * reference, so we hold a local variable through the call.
   */
  private static function emptyResult(): SummarizedResult {
    $summary = NULL;
    return new SummarizedResult($summary, []);
  }

  /**
   * Constraint creation runs exactly once per request even with multiple syncs.
   */
  public function testConstraintsAreEnsuredOnce(): void {
    $this->graphDatabase->method('rows')->willReturn([]);

    $this->sync->syncEntity('node', 'uuid-1');
    $this->sync->syncEntity('node', 'uuid-2');
    $this->sync->syncEntity('node', 'uuid-3');

    $constraintRuns = array_filter(
      $this->runs,
      static fn ($run) => str_starts_with($run['cypher'], 'CREATE CONSTRAINT'),
    );
    $this->assertCount(2, $constraintRuns, 'entity_uuid + file_uuid constraints created once.');
  }

  /**
   * SyncEntity on an unknown entity is a no-op.
   *
   * Neo4jSync never synthesizes nodes from thin air; SQL must be the source.
   */
  public function testSyncEntityNoOpsWhenSqlRowAbsent(): void {
    $this->graphDatabase->expects($this->once())
      ->method('rows')
      ->with('content_graph_entity', ['entity_type' => 'node', 'uuid' => 'ghost'])
      ->willReturn([]);

    $this->sync->syncEntity('node', 'ghost');

    $mergeRuns = array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (n:Entity'),
    );
    $this->assertEmpty($mergeRuns, 'No MERGE issued for ghost entity.');
  }

  /**
   * Happy path: SQL row present → entity MERGE + edge replace runs.
   */
  public function testSyncEntityUpsertsAndReplacesEdges(): void {
    $entityRow = [
      'entity_type' => 'node',
      'uuid' => 'node-uuid',
      'bundle' => 'article',
      'label' => 'Hello',
      'drupal_id' => '42',
      'content_hash' => str_repeat('a', 64),
      'langcode' => 'en',
      'deleted' => 0,
    ];
    $edgeRow = [
      'source_entity_type' => 'node',
      'source_uuid' => 'node-uuid',
      'target_entity_type' => 'user',
      'target_uuid' => 'user-uuid',
      'field_name' => 'uid',
      'delta' => 0,
      'edge_kind' => 'entity_reference',
      'source_revision_id' => '7',
      'target_revision_id' => NULL,
    ];
    $this->graphDatabase->method('rows')
      ->willReturnCallback(static function (string $table, array $conditions) use ($entityRow, $edgeRow) {
        if ($table === 'content_graph_entity') {
          return [$entityRow];
        }
        if ($table === 'content_graph_edge' && ($conditions['source_uuid'] ?? '') === 'node-uuid') {
          return [$edgeRow];
        }
        return [];
      });

    $this->sync->syncEntity('node', 'node-uuid');

    $merges = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (n:Entity'),
    ));
    $this->assertCount(1, $merges, 'One MERGE per entity upsert.');
    $this->assertSame('node', $merges[0]['params']['entityType']);
    $this->assertSame('node-uuid', $merges[0]['params']['uuid']);
    $this->assertSame('article', $merges[0]['params']['props']['bundle']);
    $this->assertSame('Hello', $merges[0]['params']['props']['label']);

    $edgeDeletes = array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], '[r:REFERENCES]->() DELETE r'),
    );
    $this->assertCount(1, $edgeDeletes, 'Outgoing edges purged before replacing.');

    $edgeMerges = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (src)-[r:REFERENCES'),
    ));
    $this->assertCount(1, $edgeMerges, 'One MERGE per edge.');
    $this->assertSame('node-uuid', $edgeMerges[0]['params']['sourceUuid']);
    $this->assertSame('user-uuid', $edgeMerges[0]['params']['targetUuid']);
    $this->assertSame('uid', $edgeMerges[0]['params']['fieldName']);
    $this->assertSame('entity_reference', $edgeMerges[0]['params']['edgeKind']);
  }

  /**
   * Edges with no target_uuid (unresolved references) are skipped.
   *
   * This avoids creating phantom relationships in Neo4j.
   */
  public function testEdgesWithoutTargetUuidAreSkipped(): void {
    $this->graphDatabase->method('rows')
      ->willReturnCallback(static function (string $table) {
        if ($table === 'content_graph_entity') {
          return [[
            'entity_type' => 'node',
            'uuid' => 'src-uuid',
            'bundle' => 'article',
            'label' => 'src',
            'drupal_id' => '1',
            'content_hash' => str_repeat('b', 64),
            'langcode' => 'en',
            'deleted' => 0,
          ],
          ];
        }
        if ($table === 'content_graph_edge') {
          return [
            [
              'source_entity_type' => 'node',
              'source_uuid' => 'src-uuid',
              'target_entity_type' => 'node',
              'target_uuid' => NULL,
              'field_name' => 'field_missing',
              'delta' => 0,
              'edge_kind' => 'entity_reference',
              'source_revision_id' => NULL,
              'target_revision_id' => NULL,
            ],
          ];
        }
        return [];
      });

    $this->sync->syncEntity('node', 'src-uuid');

    $edgeMerges = array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (src)-[r:REFERENCES'),
    );
    $this->assertEmpty($edgeMerges, 'No relationship issued when target_uuid is NULL.');
  }

  /**
   * File entities trigger an extra :File node + :STORES relationship.
   */
  public function testFileEntitiesUpsertFileAsset(): void {
    $this->graphDatabase->method('rows')
      ->willReturnCallback(static function (string $table) {
        if ($table === 'content_graph_entity') {
          return [[
            'entity_type' => 'file',
            'uuid' => 'file-uuid',
            'bundle' => 'image',
            'label' => 'hero.png',
            'drupal_id' => '10',
            'content_hash' => str_repeat('c', 64),
            'langcode' => NULL,
            'deleted' => 0,
          ],
          ];
        }
        if ($table === 'content_graph_asset') {
          return [[
            'file_uuid' => 'file-uuid',
            'uri' => 'public://hero.png',
            'sha256' => str_repeat('d', 64),
            'size' => 12345,
            'mime' => 'image/png',
          ],
          ];
        }
        return [];
      });

    $this->sync->syncEntity('file', 'file-uuid');

    $fileMerges = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (f:File'),
    ));
    $this->assertCount(1, $fileMerges, 'One :File MERGE per file entity.');
    $this->assertSame('public://hero.png', $fileMerges[0]['params']['props']['uri']);
    $this->assertSame(12345, $fileMerges[0]['params']['props']['bytes']);
    $this->assertSame('image/png', $fileMerges[0]['params']['props']['mimeType']);
  }

  /**
   * DeleteEntity issues DETACH DELETE for both :Entity and (file only) :File.
   */
  public function testDeleteEntityDetachesBothLabels(): void {
    $this->sync->deleteEntity('file', 'file-uuid');

    $entityDelete = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MATCH (n:Entity') && str_contains($run['cypher'], 'DETACH DELETE n'),
    ));
    $fileDelete = array_values(array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MATCH (f:File') && str_contains($run['cypher'], 'DETACH DELETE f'),
    ));
    $this->assertCount(1, $entityDelete, 'Entity DETACH DELETE issued.');
    $this->assertSame('file-uuid', $entityDelete[0]['params']['uuid']);
    $this->assertCount(1, $fileDelete, 'File DETACH DELETE issued for file entity type.');
  }

  /**
   * Non-file deletes don't touch the :File subgraph.
   */
  public function testDeleteNonFileEntitySkipsFileLabel(): void {
    $this->sync->deleteEntity('node', 'node-uuid');

    $fileDelete = array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MATCH (f:File') && str_contains($run['cypher'], 'DETACH DELETE'),
    );
    $this->assertEmpty($fileDelete, 'No :File DETACH DELETE for non-file entity types.');
  }

  /**
   * Purge() drops both labels' subgraphs.
   */
  public function testPurgeDropsEntityAndFileSubgraphs(): void {
    $this->sync->purge();

    $cyphers = array_map(static fn ($run) => $run['cypher'], $this->runs);
    $this->assertContains(
      'MATCH (n:Entity) DETACH DELETE n',
      $cyphers,
      'Purge wipes the :Entity subgraph.',
    );
    $this->assertContains(
      'MATCH (f:File) DETACH DELETE f',
      $cyphers,
      'Purge wipes the :File subgraph.',
    );
  }

  /**
   * BulkSync walks every projection row and reports counts.
   */
  public function testBulkSyncWalksProjectionAndReportsCounts(): void {
    $rows = [
      [
        'entity_type' => 'node',
        'uuid' => 'n-1',
        'bundle' => 'article',
        'label' => 'A',
        'drupal_id' => '1',
        'content_hash' => str_repeat('a', 64),
        'langcode' => 'en',
        'deleted' => 0,
      ],
      [
        'entity_type' => 'node',
        'uuid' => 'n-2',
        'bundle' => 'article',
        'label' => 'B',
        'drupal_id' => '2',
        'content_hash' => str_repeat('b', 64),
        'langcode' => 'en',
        'deleted' => 0,
      ],
    ];
    $iterator = static function (string $table, array $conditions) use ($rows) {
      if ($table === 'content_graph_entity' && ($conditions['deleted'] ?? NULL) === 0) {
        yield from $rows;
      }
      // No tombstones, no edges in this test.
    };
    $this->graphDatabase->method('iterate')->willReturnCallback($iterator);
    $this->graphDatabase->method('rows')->willReturn([]);

    $counts = $this->sync->bulkSync();

    $this->assertSame(2, $counts['entities']);
    $this->assertSame(0, $counts['deleted']);
    $merges = array_filter(
      $this->runs,
      static fn ($run) => str_contains($run['cypher'], 'MERGE (n:Entity'),
    );
    $this->assertCount(2, $merges);
  }

}
