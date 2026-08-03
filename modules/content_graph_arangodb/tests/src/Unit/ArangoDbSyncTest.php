<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_arangodb\Unit;

use Drupal\Core\Entity\EntityInterface;
use ArangoDBClient\Connection;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\content_graph_arangodb\ArangoDbSync;
use Drupal\content_graph_arangodb\EntityPayloadProviderInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for ArangoDbSync.
 *
 * The sync class wraps every AQL statement through a protected
 * `execute()` method, which the test subclasses to capture every
 * statement issued. That keeps the mocking surface narrow — no need
 * to double the ArangoDB client's HTTP / statement / cursor stack.
 * Schema operations (CollectionHandler::create, GraphHandler::createGraph)
 * are integration-level and aren't covered here; ensureSchema is
 * stubbed away by short-circuiting the schemaReady flag.
 */
#[Group('content_graph_arangodb')]
final class ArangoDbSyncTest extends TestCase {

  /**
   * Mocked content_graph SQL projection database.
   */
  private GraphDatabaseInterface $graphDatabase;

  /**
   * Mocked entity repository.
   */
  private EntityRepositoryInterface $entityRepository;

  /**
   * Mocked entity payload provider.
   */
  private EntityPayloadProviderInterface $payloadProvider;

  /**
   * AQL statements captured from the spying sync during a test.
   *
   * @var list<array{aql: string, params: array}>
   */
  private array $statements = [];

  /**
   * The sync service under test.
   */
  private ArangoDbSync $sync;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->statements = [];
    $this->graphDatabase = $this->createMock(GraphDatabaseInterface::class);
    $this->entityRepository = $this->createMock(EntityRepositoryInterface::class);
    $this->payloadProvider = $this->createMock(EntityPayloadProviderInterface::class);
    $client = $this->createMock(Connection::class);
    $logger = $this->createMock(LoggerInterface::class);

    $this->sync = $this->buildSpyingSync($client, $logger);
  }

  /**
   * SyncEntity with a missing SQL row is a no-op.
   */
  public function testSyncEntityNoOpsWhenSqlRowMissing(): void {
    $this->graphDatabase->expects($this->once())
      ->method('rows')
      ->with('content_graph_entity', ['entity_type' => 'node', 'uuid' => 'ghost'])
      ->willReturn([]);

    $this->sync->syncEntity('node', 'ghost');
    $this->assertSame([], $this->statements, 'No AQL issued for ghost entities.');
  }

  /**
   * Writes an UPSERT document plus edge replacements on the happy path.
   *
   * The document carries the normalized field payload because the
   * live entity loads successfully.
   */
  public function testSyncEntityWritesDocumentWithFieldsAndEdges(): void {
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
      ->willReturnCallback(static function (string $table, array $c) use ($entityRow, $edgeRow) {
        if ($table === 'content_graph_entity') {
          return [$entityRow];
        }
        if ($table === 'content_graph_edge' && ($c['source_uuid'] ?? '') === 'node-uuid') {
          return [$edgeRow];
        }
        return [];
      });
    $this->entityRepository->method('loadEntityByUuid')->willReturn(
      $this->createConfiguredMock(EntityInterface::class, [
        'getEntityTypeId' => 'node',
        'uuid' => 'node-uuid',
      ]),
    );
    $this->payloadProvider->method('getFields')->willReturn([
      'title' => 'Hello',
      'field_body' => 'body',
    ]);

    $this->sync->syncEntity('node', 'node-uuid');

    $upserts = array_values(array_filter(
      $this->statements,
      static fn ($s) => str_starts_with($s['aql'], 'UPSERT { _key: @key } INSERT @doc REPLACE @doc IN @@collection'),
    ));
    $this->assertNotEmpty($upserts, 'Document UPSERT issued.');
    $docUpsert = $upserts[0];
    $this->assertSame(ArangoDbSync::COLLECTION_ENTITIES, $docUpsert['params']['@collection']);
    $this->assertSame('node:node-uuid', $docUpsert['params']['key']);
    $this->assertSame('Hello', $docUpsert['params']['doc']['label']);
    $this->assertSame('article', $docUpsert['params']['doc']['bundle']);
    $this->assertSame(['title' => 'Hello', 'field_body' => 'body'], $docUpsert['params']['doc']['fields']);

    $edgeDeletes = array_values(array_filter(
      $this->statements,
      static fn ($s) => str_contains($s['aql'], 'FILTER e._from == @key REMOVE e'),
    ));
    $this->assertCount(1, $edgeDeletes, 'Outgoing edges purged before replacing.');

    $edgeUpserts = array_values(array_filter(
      $this->statements,
      static fn ($s) => str_starts_with($s['aql'], 'UPSERT { _key: @key } INSERT @doc REPLACE @doc IN @@edges'),
    ));
    $this->assertCount(1, $edgeUpserts, 'One edge UPSERT for the uid edge.');
    $this->assertSame('cg_entities/node:node-uuid', $edgeUpserts[0]['params']['doc']['_from']);
    $this->assertSame('cg_entities/user:user-uuid', $edgeUpserts[0]['params']['doc']['_to']);
    $this->assertSame('uid', $edgeUpserts[0]['params']['doc']['fieldName']);
  }

  /**
   * Edges with no target_uuid are skipped.
   *
   * Keeps the mirror free of phantom relationships pointing at nothing.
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
          return [[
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
    $this->entityRepository->method('loadEntityByUuid')->willReturn(NULL);
    $this->payloadProvider->method('getFields')->willReturn([]);

    $this->sync->syncEntity('node', 'src-uuid');

    $edgeUpserts = array_filter(
      $this->statements,
      static fn ($s) => str_contains($s['aql'], 'IN @@edges') && str_contains($s['aql'], 'INSERT'),
    );
    $this->assertEmpty($edgeUpserts, 'No edge UPSERT when target_uuid is NULL.');
  }

  /**
   * File entity edges land in the cg_files collection, not cg_entities.
   */
  public function testFileTargetEdgesPointAtFilesCollection(): void {
    $this->graphDatabase->method('rows')
      ->willReturnCallback(static function (string $table) {
        if ($table === 'content_graph_entity') {
          return [[
            'entity_type' => 'node',
            'uuid' => 'host-uuid',
            'bundle' => 'article',
            'label' => 'host',
            'drupal_id' => '99',
            'content_hash' => str_repeat('c', 64),
            'langcode' => 'en',
            'deleted' => 0,
          ],
          ];
        }
        if ($table === 'content_graph_edge') {
          return [[
            'source_entity_type' => 'node',
            'source_uuid' => 'host-uuid',
            'target_entity_type' => 'file',
            'target_uuid' => 'file-uuid',
            'field_name' => 'field_image',
            'delta' => 0,
            'edge_kind' => 'file',
            'source_revision_id' => NULL,
            'target_revision_id' => NULL,
          ],
          ];
        }
        return [];
      });
    $this->entityRepository->method('loadEntityByUuid')->willReturn(NULL);
    $this->payloadProvider->method('getFields')->willReturn([]);

    $this->sync->syncEntity('node', 'host-uuid');

    $edgeUpserts = array_values(array_filter(
      $this->statements,
      static fn ($s) => str_starts_with($s['aql'], 'UPSERT { _key: @key } INSERT @doc REPLACE @doc IN @@edges'),
    ));
    $this->assertCount(1, $edgeUpserts);
    $this->assertSame('cg_files/file-uuid', $edgeUpserts[0]['params']['doc']['_to']);
  }

  /**
   * File entities trigger a cg_files upsert alongside cg_entities.
   */
  public function testFileEntityWritesFilesDocument(): void {
    $this->graphDatabase->method('rows')
      ->willReturnCallback(static function (string $table) {
        if ($table === 'content_graph_entity') {
          return [[
            'entity_type' => 'file',
            'uuid' => 'file-uuid',
            'bundle' => 'image',
            'label' => 'hero.png',
            'drupal_id' => '10',
            'content_hash' => str_repeat('d', 64),
            'langcode' => NULL,
            'deleted' => 0,
          ],
          ];
        }
        if ($table === 'content_graph_asset') {
          return [[
            'file_uuid' => 'file-uuid',
            'uri' => 'public://hero.png',
            'sha256' => str_repeat('e', 64),
            'size' => 12345,
            'mime' => 'image/png',
          ],
          ];
        }
        return [];
      });
    $this->entityRepository->method('loadEntityByUuid')->willReturn(NULL);
    $this->payloadProvider->method('getFields')->willReturn([]);

    $this->sync->syncEntity('file', 'file-uuid');

    $filesUpserts = array_values(array_filter(
      $this->statements,
      static fn ($s) => str_starts_with($s['aql'], 'UPSERT { _key: @key } INSERT @doc REPLACE @doc IN @@collection')
        && ($s['params']['@collection'] ?? '') === ArangoDbSync::COLLECTION_FILES,
    ));
    $this->assertCount(1, $filesUpserts);
    $this->assertSame('public://hero.png', $filesUpserts[0]['params']['doc']['uri']);
    $this->assertSame(12345, $filesUpserts[0]['params']['doc']['bytes']);
  }

  /**
   * DeleteEntity removes incident edges then the document.
   */
  public function testDeleteEntityRemovesEdgesThenDocument(): void {
    $this->sync->deleteEntity('node', 'gone-uuid');

    $aqlList = array_map(static fn ($s) => $s['aql'], $this->statements);
    $this->assertCount(2, $aqlList, 'Two AQL statements: edges then document.');
    $this->assertStringContainsString('@key OR e._to == @key', $aqlList[0]);
    $this->assertStringContainsString('FILTER d._key == @key REMOVE d', $aqlList[1]);
  }

  /**
   * Deleting a file entity also removes the cg_files document.
   */
  public function testDeleteFileEntityRemovesFilesDoc(): void {
    $this->sync->deleteEntity('file', 'file-uuid');

    $filesRemoval = array_filter(
      $this->statements,
      static fn ($s) => str_contains($s['aql'], 'FILTER f._key == @key REMOVE f IN @@files'),
    );
    $this->assertCount(1, $filesRemoval);
  }

  /**
   * Non-file deletes don't touch cg_files.
   */
  public function testDeleteNonFileSkipsFilesCollection(): void {
    $this->sync->deleteEntity('node', 'node-uuid');

    $filesRemoval = array_filter(
      $this->statements,
      static fn ($s) => str_contains($s['aql'], '@@files'),
    );
    $this->assertEmpty($filesRemoval);
  }

  /**
   * BulkSync walks the projection iterator and reports counts.
   *
   * Calls syncEntity once per row.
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
    $iterator = static function (string $table, array $c) use ($rows) {
      if ($table === 'content_graph_entity' && ($c['deleted'] ?? NULL) === 0) {
        yield from $rows;
      }
    };
    $this->graphDatabase->method('iterate')->willReturnCallback($iterator);
    $this->graphDatabase->method('rows')->willReturn([]);
    $this->entityRepository->method('loadEntityByUuid')->willReturn(NULL);
    $this->payloadProvider->method('getFields')->willReturn([]);

    $counts = $this->sync->bulkSync();

    $this->assertSame(2, $counts['entities']);
    $this->assertSame(0, $counts['deleted']);
    $documentUpserts = array_filter(
      $this->statements,
      static fn ($s) => ($s['params']['@collection'] ?? '') === ArangoDbSync::COLLECTION_ENTITIES,
    );
    $this->assertCount(2, $documentUpserts);
  }

  /**
   * Builds a sync subclass that captures every AQL statement executed.
   *
   * Also short-circuits the schema readiness flag so ensureSchema is a
   * no-op in tests.
   */

  /**
   * Builds a language manager whose default language is English.
   *
   * The mirror picks the default-language projection row deterministically
   * rather than whichever row came back first.
   */
  private function languageManager(): LanguageManagerInterface {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $manager = $this->createMock(LanguageManagerInterface::class);
    $manager->method('getDefaultLanguage')->willReturn($language);
    return $manager;
  }

  /**
   * Builds an ArangoDbSync that captures AQL instead of executing it.
   *
   * @param \ArangoDBClient\Connection $client
   *   Stub connection; never used, since execute() is overridden.
   * @param \Psr\Log\LoggerInterface $logger
   *   Stub logger.
   *
   * @return \Drupal\content_graph_arangodb\ArangoDbSync
   *   A sync that records every statement in the test's array.
   */
  private function buildSpyingSync(Connection $client, LoggerInterface $logger): ArangoDbSync {
    $statementsRef = &$this->statements;
    return new class(
      $client,
      $this->graphDatabase,
      $this->entityRepository,
      $this->payloadProvider,
      $logger,
      $this->languageManager(),
      $statementsRef,
    ) extends ArangoDbSync {
      /**
       * Reference to the outer test's captured statements array.
       */
      private array $capturedStatements;

      public function __construct(
        Connection $a,
        GraphDatabaseInterface $b,
        EntityRepositoryInterface $c,
        EntityPayloadProviderInterface $d,
        LoggerInterface $e,
        LanguageManagerInterface $f,
        array &$statementsRef,
      ) {
        parent::__construct($a, $b, $c, $d, $e, $f);
        $this->capturedStatements = &$statementsRef;
        // Bypass real schema creation. The test isn't covering the
        // CollectionHandler / GraphHandler interactions (those are
        // integration-level).
        $reflection = new \ReflectionProperty(ArangoDbSync::class, 'schemaReady');
        $reflection->setValue($this, TRUE);
      }

      /**
       * {@inheritdoc}
       */
      protected function execute(string $aql, array $bindVars = []): void {
        $this->capturedStatements[] = ['aql' => $aql, 'params' => $bindVars];
      }

    };
  }

}
