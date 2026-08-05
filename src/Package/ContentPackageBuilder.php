<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\TrashAwareLoader;
use Drupal\content_graph\GraphTraversalInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;

/**
 * Default orchestrator for promotion package creation.
 *
 * Build() streams entities through the writer one at a time: each closure
 * row is loaded, serialized via its provider, written to the zip, and
 * discarded before the next iteration. Peak memory holds one payload at a
 * time plus the closure metadata, not every payload simultaneously.
 *
 * preview() retains a buffered pipeline because operators inspect the
 * result interactively; preview output is intentionally small and never
 * runs against bulk modes.
 *
 * Entities flagged deleted by the closure, or whose provider returned an
 * empty payload (config entities, opt-out providers), are skipped and
 * reported in the build report so omissions are auditable.
 */
final class ContentPackageBuilder implements ContentPackageBuilderInterface {

  /**
   * Entities per load query.
   *
   * Sized to balance two concerns at scale:
   * - too small (e.g. 1) yields N+1 queries against MySQL and dominates total
   *   time for large exports;
   * - too large (e.g. 1000) holds too many ContentEntityInterface objects
   *   plus their field values in memory at once.
   *
   * 50 keeps peak in-flight payload count low while cutting query count by
   * 50× versus per-entity loading.
   */
  private const LOAD_BATCH_SIZE = 50;

  public function __construct(
    private readonly GraphTraversalInterface $traversal,
    private readonly ContentGraphProviderManagerInterface $providerManager,
    private readonly StructuralDependencyCollectorInterface $structuralCollector,
    private readonly AssetCollectorInterface $assetCollector,
    private readonly PackageManifestBuilderInterface $manifestBuilder,
    private readonly PackageWriterInterface $writer,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly UuidInterface $uuidGenerator,
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly TrashAwareLoader $trashAwareLoader,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function build(
    array $roots,
    string $outputPath,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array {
    $closure = $this->traversal->dependencyClosure($roots);
    return $this->streamPackage(
      closureRows: $closure['entities'],
      graph: [
        'schema' => 'drupal-content-graph-package-graph/v1',
        'roots' => array_values($roots),
        'entities' => $closure['entities'],
        'edges' => $closure['edges'],
        'missing' => $closure['missing'],
        'cycles' => $closure['cycles'],
      ],
      edgeCount: count($closure['edges']),
      missing: $closure['missing'],
      cycles: $closure['cycles'],
      roots: $roots,
      outputPath: $outputPath,
      operatorUuid: $operatorUuid,
      options: $options,
      progress: $progress,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function preview(
    array $roots,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array {
    $assembled = $this->assembleForPreview($roots, $operatorUuid, $options);
    return [
      'manifest' => $assembled['manifest'],
      'report' => $assembled['report'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildBulk(
    string $outputPath,
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array {
    [$closureRows, $edges] = $this->loadBulkClosure($entityTypes);
    return $this->streamPackage(
      closureRows: $closureRows,
      graph: [
        'schema' => 'drupal-content-graph-package-graph/v1',
        'mode' => 'bulk',
        'entity_types' => $entityTypes ?? [],
        'roots' => [],
        'entities' => $closureRows,
        'edges' => $edges,
        'missing' => [],
        'cycles' => [],
      ],
      edgeCount: count($edges),
      missing: [],
      cycles: [],
      roots: [],
      outputPath: $outputPath,
      operatorUuid: $operatorUuid,
      options: $options,
      progress: $progress,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function previewBulk(
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array {
    [$closureRows, $edges] = $this->loadBulkClosure($entityTypes);
    $this->structuralCollector->reset();
    $warnings = [];
    $skipped = [];
    $entityCount = 0;
    $fileEntities = [];

    foreach ($this->iterateBatchedClosure($closureRows) as [$row, $entity]) {
      $result = $this->processLoadedEntityForPreview($row, $entity);
      if ($result['skipped'] !== NULL) {
        $skipped[] = $result['skipped'];
        continue;
      }
      $entityCount++;
      foreach ($result['warnings'] as $warning) {
        $warnings[] = $warning;
      }
      if ($result['file'] !== NULL) {
        $fileEntities[] = $result['file'];
      }
    }

    $includePrivate = (bool) ($options['include_private'] ?? FALSE);
    $assetResult = $this->assetCollector->collect($fileEntities, $includePrivate);
    foreach ($assetResult['warnings'] as $warning) {
      $warnings[] = $warning;
    }

    $manifest = $this->manifestBuilder->build(
      packageUuid: $this->uuidGenerator->generate(),
      roots: [],
      requires: $this->structuralCollector->finalize(),
      entityCount: $entityCount,
      edgeCount: count($edges),
      assetCount: count($assetResult['assets']),
      createdTimestamp: $this->time->getRequestTime(),
      createdByUuid: $operatorUuid,
      sourceSiteUuid: (string) $this->configFactory->get('system.site')->get('uuid'),
      sourceBaseUrl: $options['source_base_url'] ?? NULL,
      warnings: $warnings,
    );

    return [
      'manifest' => $manifest,
      'report' => [
        'counts' => [
          'entities' => $entityCount,
          'edges' => count($edges),
          'assets' => count($assetResult['assets']),
        ],
        'warnings' => $warnings,
        'skipped' => $skipped,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildChunked(
    string $outputDir,
    int $chunkSize,
    ?array $entityTypes = NULL,
    ?string $operatorUuid = NULL,
    array $options = [],
    ?callable $progress = NULL,
  ): array {
    if ($chunkSize < 1) {
      throw new \InvalidArgumentException('chunkSize must be at least 1.');
    }
    if (!is_dir($outputDir) || !is_writable($outputDir)) {
      throw new \InvalidArgumentException(sprintf('Output directory %s is missing or not writable.', $outputDir));
    }
    [$allClosureRows, $allEdges] = $this->loadBulkClosure($entityTypes);
    if ($allClosureRows === []) {
      return [
        'chunks' => [],
        'totals' => [
          'entities' => 0,
          'edges' => 0,
          'assets' => 0,
          'warnings' => 0,
          'skipped' => 0,
          'oversized' => 0,
        ],
      ];
    }

    // Cluster-aware chunking: compute each candidate's outgoing
    // closure in-memory (we already have every edge loaded), then
    // pack clusters into chunks via ChunkPacker. Self-contained
    // chunks — every entity an entry references rides in the same
    // chunk — eliminates the cross-chunk-reference footgun the
    // old sequential-id chunker had.
    $rowsByKey = [];
    foreach ($allClosureRows as $row) {
      $rowsByKey[$row['entity_type'] . ':' . $row['uuid']] = $row;
    }
    $adjacency = $this->buildAdjacencyMap($allEdges, $rowsByKey);
    $rootClusters = $this->selectRootClusters($rowsByKey, $adjacency);
    $chunks = (new ChunkPacker())->pack($rootClusters, $chunkSize);

    $reports = [];
    $totals = [
      'entities' => 0,
      'edges' => 0,
      'assets' => 0,
      'warnings' => 0,
      'skipped' => 0,
      'oversized' => 0,
    ];
    $chunkIndex = 1;

    foreach ($chunks as $chunk) {
      $chunkSet = array_flip($chunk->entityKeys);
      $chunkRows = [];
      foreach ($chunk->entityKeys as $key) {
        if (isset($rowsByKey[$key])) {
          $chunkRows[] = $rowsByKey[$key];
        }
      }
      // Every chunk is self-contained, so every edge whose source
      // is in the chunk also has its target in the chunk. We still
      // filter on both endpoints so a stale edge to a deleted
      // target (uuid NULL or unknown) doesn't sneak in.
      $chunkEdges = [];
      foreach ($allEdges as $edge) {
        $srcKey = $edge['source_entity_type'] . ':' . $edge['source_uuid'];
        $tgtUuid = $edge['target_uuid'] ?? '';
        if ($tgtUuid === '') {
          continue;
        }
        $tgtKey = $edge['target_entity_type'] . ':' . $tgtUuid;
        if (isset($chunkSet[$srcKey], $chunkSet[$tgtKey])) {
          $chunkEdges[] = $edge;
        }
      }

      $outputPath = sprintf('%s/pkg-%04d.zip', rtrim($outputDir, '/'), $chunkIndex);
      if (file_exists($outputPath)) {
        throw new \RuntimeException(sprintf(
          'Refusing to overwrite existing chunk at %s. Remove existing pkg-*.zip files before rerunning.',
          $outputPath,
        ));
      }

      $report = $this->streamPackage(
        closureRows: $chunkRows,
        graph: [
          'schema' => 'drupal-content-graph-package-graph/v1',
          'mode' => 'cluster_chunk',
          'cluster_only' => TRUE,
          'chunk_oversized' => $chunk->oversized,
          'chunk_index' => $chunkIndex,
          'entity_types' => $entityTypes ?? [],
          'roots' => $chunk->rootSelectors,
          'entities' => $chunkRows,
          'edges' => $chunkEdges,
          'missing' => [],
          'cycles' => [],
        ],
        edgeCount: count($chunkEdges),
        missing: [],
        cycles: [],
        // Pass the chunk's cluster roots through to the manifest so
        // each chunk's manifest.json carries the entities that drove
        // its contents. Diagnostic only; the applier doesn't read it.
        roots: $chunk->rootSelectors,
        outputPath: $outputPath,
        operatorUuid: $operatorUuid,
        options: $options,
        progress: $progress,
      );

      if ($chunk->oversized) {
        $report['warnings'][] = sprintf(
          'Chunk pkg-%04d.zip exceeds the configured chunk-size of %d entities (%d entities) because a single cluster was larger than the cap. Shipped intact to preserve data fidelity.',
          $chunkIndex,
          $chunkSize,
          $chunk->size(),
        );
        $totals['oversized']++;
      }

      $reports[] = $report;
      $totals['entities'] += $report['counts']['entities'];
      $totals['edges'] += $report['counts']['edges'];
      $totals['assets'] += $report['counts']['assets'];
      $totals['warnings'] += count($report['warnings']);
      $totals['skipped'] += count($report['skipped']);
      $chunkIndex++;
    }

    return [
      'chunks' => $reports,
      'totals' => $totals,
    ];
  }

  /**
   * Builds an outgoing-edge adjacency map over the loaded edges.
   *
   * Only keys that exist in the projection rows are kept. Edges with no
   * target_uuid (unresolved references) and edges to entities not in
   * the bulk scope are excluded so a cluster never pulls in an entity
   * we won't actually package.
   *
   * @param list<array> $edges
   *   The loaded edge rows.
   * @param array<string, array> $rowsByKey
   *   Projection rows keyed by entity_type:uuid.
   *
   * @return array<string, list<string>>
   *   Adjacency map from source key to its list of target keys.
   */
  private function buildAdjacencyMap(array $edges, array $rowsByKey): array {
    $adjacency = [];
    foreach ($edges as $edge) {
      $tgtUuid = $edge['target_uuid'] ?? '';
      if ($tgtUuid === '') {
        continue;
      }
      $srcKey = $edge['source_entity_type'] . ':' . $edge['source_uuid'];
      $tgtKey = $edge['target_entity_type'] . ':' . $tgtUuid;
      if (!isset($rowsByKey[$srcKey]) || !isset($rowsByKey[$tgtKey])) {
        continue;
      }
      $adjacency[$srcKey][] = $tgtKey;
    }
    return $adjacency;
  }

  /**
   * Selects root clusters from the projection rows.
   *
   * Walks the rows in descending outdegree order so host-like
   * entities (many outgoing references) become roots first and
   * absorb their downstream leaves. Leaves only become roots
   * themselves when nothing already-rooted reached them.
   *
   * @param array<string, array> $rowsByKey
   *   Projection rows keyed by entity_type:uuid.
   * @param array<string, list<string>> $adjacency
   *   Outgoing-edge adjacency map.
   *
   * @return list<RootCluster>
   *   The selected root clusters covering every row.
   */
  private function selectRootClusters(array $rowsByKey, array $adjacency): array {
    $outdegree = [];
    foreach ($rowsByKey as $key => $_row) {
      $outdegree[$key] = count($adjacency[$key] ?? []);
    }
    $candidates = array_keys($rowsByKey);
    usort($candidates, static function (string $a, string $b) use ($outdegree): int {
      $diff = $outdegree[$b] - $outdegree[$a];
      // Stable tiebreaker by key so the packer's output is deterministic.
      return $diff !== 0 ? $diff : strcmp($a, $b);
    });

    $covered = [];
    $clusters = [];
    foreach ($candidates as $key) {
      if (isset($covered[$key])) {
        continue;
      }
      $clusterKeys = $this->walkCluster($key, $adjacency);
      foreach ($clusterKeys as $clusterKey) {
        $covered[$clusterKey] = TRUE;
      }
      [$type, $uuid] = explode(':', $key, 2);
      $clusters[] = new RootCluster(
        ['entity_type' => $type, 'uuid' => $uuid],
        $clusterKeys,
      );
    }
    return $clusters;
  }

  /**
   * BFS-walks the outgoing closure from one root.
   *
   * @param string $root
   *   The root entity key to walk from.
   * @param array<string, list<string>> $adjacency
   *   Outgoing-edge adjacency map.
   *
   * @return list<string>
   *   Visited entity keys in BFS order (root first, then breadth-first
   *   descendants). The order is deterministic so the packer can
   *   produce reproducible output.
   */
  private function walkCluster(string $root, array $adjacency): array {
    $visitedSet = [$root => TRUE];
    $visitedOrdered = [$root];
    $frontier = [$root];
    while ($frontier !== []) {
      $next = [];
      foreach ($frontier as $node) {
        foreach ($adjacency[$node] ?? [] as $neighbor) {
          if (!isset($visitedSet[$neighbor])) {
            $visitedSet[$neighbor] = TRUE;
            $visitedOrdered[] = $neighbor;
            $next[] = $neighbor;
          }
        }
      }
      $frontier = $next;
    }
    return $visitedOrdered;
  }

  /**
   * Loads the bulk-mode closure from the graph projection.
   *
   * Two modes, both returning [closureRows, edges]:
   *
   * - `--all` (entityTypes NULL/empty): every projection entity + every
   *   edge. Single full scan.
   * - `--entity-types=foo,bar`: every entity of those types treated as a
   *   root, then the transitive outgoing closure walked via CTE. Pulls
   *   in referenced entities of other types (e.g. paragraphs/media/users
   *   referenced from typed-bulk nodes). Operators get full intact
   *   packages without having to enumerate every dependency type.
   *
   * The entity row list is materialized so it can be grouped by type in
   * the streaming loader — at bulk scale this costs ~200 bytes per
   * entity, well within budget compared with the per-entity payloads it
   * replaces.
   *
   * @param list<string>|null $entityTypes
   *   Entity type IDs to scope the closure to, or NULL for everything.
   *
   * @return array{0: list<array>, 1: list<array>}
   *   A tuple of [closure rows, edges].
   */
  private function loadBulkClosure(?array $entityTypes): array {
    if ($entityTypes === NULL || $entityTypes === []) {
      $entities = [];
      foreach ($this->graphDatabase->iterate('content_graph_entity', ['deleted' => 0], ['id' => 'ASC']) as $row) {
        $entities[] = $row;
      }
      $edges = [];
      foreach ($this->graphDatabase->iterate('content_graph_edge', [], ['id' => 'ASC']) as $row) {
        $edges[] = $row;
      }
      return [$entities, $edges];
    }

    // Typed bulk: walk the outgoing closure starting from every entity
    // of the requested types. Referenced entities of other types (e.g.
    // paragraphs referenced from a typed-bulk-of-nodes export) join the
    // package so the result is self-contained.
    $reachable = $this->traversal->reachableFromTypes($entityTypes);
    if ($reachable === []) {
      return [[], []];
    }
    $uuidsByType = [];
    foreach ($reachable as $tuple) {
      $uuidsByType[$tuple['entity_type']][] = $tuple['uuid'];
    }

    $entities = [];
    foreach ($uuidsByType as $type => $uuids) {
      foreach ($this->graphDatabase->iterate(
        'content_graph_entity',
        ['deleted' => 0, 'entity_type' => $type, 'uuid' => $uuids],
        ['id' => 'ASC'],
      ) as $row) {
        $entities[] = $row;
      }
    }
    $edges = [];
    foreach ($uuidsByType as $type => $uuids) {
      foreach ($this->graphDatabase->iterate(
        'content_graph_edge',
        ['source_entity_type' => $type, 'source_uuid' => $uuids],
        ['id' => 'ASC'],
      ) as $row) {
        $edges[] = $row;
      }
    }
    // Deterministic streaming order regardless of the per-type
    // load grouping above.
    usort($entities, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
    usort($edges, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
    return [$entities, $edges];
  }

  /**
   * Buffered single-entity processor used by previewBulk (no writer calls).
   *
   * @return array{
   *   skipped: array{entity_type: string, uuid: string, reason: string}|null,
   *   warnings: list<string>,
   *   file: \Drupal\file\FileInterface|null,
   *   }
   */
  private function processLoadedEntityForPreview(array $row, ?EntityInterface $entity): array {
    $entityType = (string) $row['entity_type'];
    $uuid = (string) $row['uuid'];
    $emptyResult = ['warnings' => [], 'file' => NULL];

    if ((int) ($row['deleted'] ?? 0) === 1) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'deleted']] + $emptyResult;
    }
    if ($entity === NULL) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'unloadable']] + $emptyResult;
    }
    $provider = $this->providerManager->getProviderForEntity($entity);
    if ($provider === NULL) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'no_provider']] + $emptyResult;
    }
    $payload = $provider->serializeForPackage($entity);
    if ($payload === []) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'provider_opted_out']] + $emptyResult;
    }
    if ($entity instanceof ContentEntityInterface) {
      $this->structuralCollector->addEntity($entity);
    }
    $warnings = [];
    if (!empty($payload['warnings'])) {
      foreach ($payload['warnings'] as $warning) {
        $warnings[] = sprintf('[%s:%s] %s', $entityType, $uuid, $warning);
      }
    }
    return [
      'skipped' => NULL,
      'warnings' => $warnings,
      'file' => $entity instanceof FileInterface ? $entity : NULL,
    ];
  }

  /**
   * Streams the package end-to-end through the writer.
   *
   * @param array $closureRows
   *   Closure entity rows to stream through the serializer.
   * @param array $graph
   *   The graph.json payload (written first; metadata only, lightweight).
   * @param int $edgeCount
   *   Edge count for the manifest's counts block.
   * @param array $missing
   *   Closure missing-reference rows for warning generation.
   * @param array $cycles
   *   Closure cycle paths for warning generation.
   * @param array $roots
   *   Root selectors recorded in the manifest.
   * @param string $outputPath
   *   Absolute filesystem path for the output package zip.
   * @param string|null $operatorUuid
   *   UUID of the operator building the package, or NULL when unknown.
   * @param array $options
   *   Build options such as include_private and source_base_url.
   * @param callable|null $progress
   *   Optional progress callback invoked per processed row.
   *
   * @return array
   *   The build report.
   */
  private function streamPackage(
    array $closureRows,
    array $graph,
    int $edgeCount,
    array $missing,
    array $cycles,
    array $roots,
    string $outputPath,
    ?string $operatorUuid,
    array $options,
    ?callable $progress = NULL,
  ): array {
    $packageUuid = $this->uuidGenerator->generate();
    $includePrivate = (bool) ($options['include_private'] ?? FALSE);
    $sourceBaseUrl = $options['source_base_url'] ?? NULL;
    $warnings = [];
    $skipped = [];
    $entityCount = 0;
    $fileEntities = [];
    $totalRows = count($closureRows);
    $rowsSeen = 0;

    $this->structuralCollector->reset();
    $this->writer->open($outputPath);

    try {
      $this->writer->writeGraph($graph);

      foreach ($this->iterateBatchedClosure($closureRows) as [$row, $entity]) {
        $rowsSeen++;
        $result = $this->processLoadedEntity($row, $entity);
        if ($result['skipped'] !== NULL) {
          $skipped[] = $result['skipped'];
          if ($progress !== NULL) {
            $progress($rowsSeen, $totalRows, $row);
          }
          continue;
        }
        $entityCount++;
        foreach ($result['warnings'] as $warning) {
          $warnings[] = $warning;
        }
        if ($result['file'] !== NULL) {
          $fileEntities[] = $result['file'];
        }
        if ($progress !== NULL) {
          $progress($rowsSeen, $totalRows, $row);
        }
      }

      $assetResult = $this->assetCollector->collect($fileEntities, $includePrivate);
      foreach ($assetResult['warnings'] as $warning) {
        $warnings[] = $warning;
      }
      // Asset negotiation. When the caller supplies an `asset_probe`
      // callable, ask it which sha256 digests the destination already holds
      // and leave those bytes out. assets.json below still lists every row,
      // so the target can resolve each File entity; only the bytes are
      // omitted, and AssetApplier short-circuits on its own content check
      // before it would ever read the missing package entry. checksums.json
      // is composed at close() from what was actually written, so skipped
      // entries drop out of it automatically.
      $skipHashes = $this->negotiatedAssetHashes($assetResult['assets'], $options);
      $omittedAssets = 0;
      foreach ($assetResult['assets'] as $asset) {
        if (isset($skipHashes[$asset->sha256])) {
          $omittedAssets++;
          continue;
        }
        $this->writer->writeAsset($asset);
      }
      if ($omittedAssets > 0) {
        $warnings[] = sprintf(
          '%d asset(s) already present on the destination were omitted from the package.',
          $omittedAssets,
        );
      }
      if ($assetResult['assets'] !== []) {
        $this->writer->writeAssetsManifest([
          'schema' => 'drupal-content-graph-assets-manifest/v1',
          'assets' => array_map(
            static fn (Asset $a): array => $a->toManifestRow(),
            $assetResult['assets'],
          ),
        ]);
      }

      foreach ($missing as $row) {
        $warnings[] = sprintf(
          'Closure references missing entity %s:%s',
          $row['target_entity_type'],
          (string) ($row['target_uuid'] ?? $row['target_id'] ?? 'unknown'),
        );
      }
      foreach ($cycles as $cycle) {
        $warnings[] = 'Dependency cycle detected: ' . implode(' -> ', $cycle['path']);
      }

      $manifest = $this->manifestBuilder->build(
        packageUuid: $packageUuid,
        roots: $roots,
        requires: $this->structuralCollector->finalize(),
        entityCount: $entityCount,
        edgeCount: $edgeCount,
        assetCount: count($assetResult['assets']),
        createdTimestamp: $this->time->getRequestTime(),
        createdByUuid: $operatorUuid,
        sourceSiteUuid: (string) $this->configFactory->get('system.site')->get('uuid'),
        sourceBaseUrl: $sourceBaseUrl,
        warnings: $warnings,
      );
      $this->writer->writeManifest($manifest);
      $this->writer->close();
    }
    catch (\Throwable $e) {
      $this->writer->abort();
      throw $e;
    }

    return [
      'package_uuid' => $packageUuid,
      'output_path' => $outputPath,
      'counts' => [
        'entities' => $entityCount,
        'edges' => $edgeCount,
        'assets' => count($assetResult['assets']),
      ],
      'warnings' => $warnings,
      'skipped' => $skipped,
    ];
  }

  /**
   * Yields (row, entity) pairs after batch-loading by entity type.
   *
   * Closure rows are grouped by entity type and loaded in chunks of
   * LOAD_BATCH_SIZE via a single loadByProperties() call per chunk. After
   * each chunk the entity storage cache is cleared so a 100k-entity export
   * does not pin every loaded entity in Drupal's static cache.
   *
   * Rows the storage cannot resolve (deleted, missing entity type, etc.)
   * are yielded with a NULL entity so the caller can record a skip reason
   * and continue.
   *
   * @return \Generator<int, array{0: array, 1: \Drupal\Core\Entity\EntityInterface|null}>
   *   Yields [closure row, loaded entity or NULL] tuples.
   */
  private function iterateBatchedClosure(array $closureRows): \Generator {
    $byType = [];
    foreach ($closureRows as $row) {
      $byType[(string) $row['entity_type']][] = $row;
    }

    foreach ($byType as $entityType => $rows) {
      if (!$this->entityTypeManager->hasDefinition($entityType)) {
        foreach ($rows as $row) {
          yield [$row, NULL];
        }
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entityType);
      $uuidKey = $this->entityTypeManager->getDefinition($entityType)->getKey('uuid');

      foreach (array_chunk($rows, self::LOAD_BATCH_SIZE) as $chunk) {
        $uuids = array_values(array_unique(array_map(
          static fn (array $row): string => (string) $row['uuid'],
          $chunk,
        )));
        $loadedByUuid = $this->loadChunkByUuid($storage, $uuids, $uuidKey, $entityType);

        foreach ($chunk as $row) {
          $uuid = (string) $row['uuid'];
          yield [$row, $loadedByUuid[$uuid] ?? NULL];
        }

        // Drupal keeps every loaded entity in a per-storage static cache.
        // Reset between chunks so long-running exports do not pile up.
        $storage->resetCache();
      }
    }
  }

  /**
   * Loads a chunk of entities by UUID and returns them keyed by UUID.
   *
   * Some entity types do not declare uuid as a queryable property even
   * though every entity instance carries one. Batched loadByProperties
   * on those types throws a QueryException from the SQL Tables joiner.
   * On any failure (missing key, non-queryable field, custom storage)
   * fall back to the EntityRepository's per-uuid loader, which costs
   * one query per entity but is universally compatible.
   *
   * @return array<string, \Drupal\Core\Entity\EntityInterface>
   *   Loaded entities keyed by UUID.
   */
  private function loadChunkByUuid($storage, array $uuids, string|false $uuidKey, string $entityType): array {
    if ($uuids === []) {
      return [];
    }
    if ($uuidKey !== FALSE && $uuidKey !== '') {
      try {
        // Via the trash-aware loader: Trash hides soft-deleted entities
        // from ordinary loads, and a trashed entity is exactly what a
        // deletion push needs to package.
        $loaded = $this->trashAwareLoader->loadByUuids($entityType, $uuids);
        $byUuid = [];
        foreach ($loaded as $entity) {
          if ($entity instanceof EntityInterface) {
            $byUuid[(string) $entity->uuid()] = $entity;
          }
        }
        return $byUuid;
      }
      catch (\Throwable) {
        // Fall through to per-uuid loader below.
      }
    }
    $byUuid = [];
    foreach ($uuids as $uuid) {
      $entity = $this->trashAwareLoader->loadByUuid($entityType, $uuid);
      if ($entity instanceof EntityInterface) {
        $byUuid[(string) $entity->uuid()] = $entity;
      }
    }
    return $byUuid;
  }

  /**
   * Serializes a single already-loaded entity and streams it to the writer.
   *
   * @return array{
   *   skipped: array{entity_type: string, uuid: string, reason: string}|null,
   *   warnings: list<string>,
   *   file: \Drupal\file\FileInterface|null,
   *   }
   */
  private function processLoadedEntity(array $row, ?EntityInterface $entity): array {
    $entityType = (string) $row['entity_type'];
    $uuid = (string) $row['uuid'];
    $emptyResult = ['warnings' => [], 'file' => NULL];

    if ((int) ($row['deleted'] ?? 0) === 1) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'deleted']] + $emptyResult;
    }
    if ($entity === NULL) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'unloadable']] + $emptyResult;
    }
    $provider = $this->providerManager->getProviderForEntity($entity);
    if ($provider === NULL) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'no_provider']] + $emptyResult;
    }
    $payload = $provider->serializeForPackage($entity);
    if ($payload === []) {
      return ['skipped' => ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'provider_opted_out']] + $emptyResult;
    }

    $this->writer->writeEntity($this->packagePath($entityType, $uuid), $payload);
    if ($entity instanceof ContentEntityInterface) {
      $this->structuralCollector->addEntity($entity);
    }

    $warnings = [];
    if (!empty($payload['warnings'])) {
      foreach ($payload['warnings'] as $warning) {
        $warnings[] = sprintf('[%s:%s] %s', $entityType, $uuid, $warning);
      }
    }

    return [
      'skipped' => NULL,
      'warnings' => $warnings,
      'file' => $entity instanceof FileInterface ? $entity : NULL,
    ];
  }

  /**
   * Buffered assembly path used by preview() only.
   *
   * Preview is small-N (operator inspection), so memory pressure is a
   * non-issue and a buffered structure is simpler to surface as JSON.
   *
   * @return array{
   *   manifest: array,
   *   report: array{
   *     package_uuid: string,
   *     counts: array{entities: int, edges: int, assets: int},
   *     warnings: list<string>,
   *     skipped: list<array{
   *       entity_type: string,
   *       uuid: string,
   *       reason: string,
   *     }>,
   *   },
   *   }
   */
  private function assembleForPreview(array $roots, ?string $operatorUuid, array $options): array {
    $packageUuid = $this->uuidGenerator->generate();
    $includePrivate = (bool) ($options['include_private'] ?? FALSE);
    $sourceBaseUrl = $options['source_base_url'] ?? NULL;
    $warnings = [];
    $skipped = [];

    $closure = $this->traversal->dependencyClosure($roots);
    $this->structuralCollector->reset();

    $entityCount = 0;
    $fileEntities = [];
    foreach ($closure['entities'] as $row) {
      $entityType = (string) $row['entity_type'];
      $uuid = (string) $row['uuid'];

      if ((int) ($row['deleted'] ?? 0) === 1) {
        $skipped[] = ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'deleted'];
        continue;
      }
      $entity = $this->loadEntityByUuid($entityType, $uuid);
      if ($entity === NULL) {
        $skipped[] = ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'unloadable'];
        continue;
      }
      $provider = $this->providerManager->getProviderForEntity($entity);
      if ($provider === NULL) {
        $skipped[] = ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'no_provider'];
        continue;
      }
      $payload = $provider->serializeForPackage($entity);
      if ($payload === []) {
        $skipped[] = ['entity_type' => $entityType, 'uuid' => $uuid, 'reason' => 'provider_opted_out'];
        continue;
      }
      $entityCount++;
      if ($entity instanceof ContentEntityInterface) {
        $this->structuralCollector->addEntity($entity);
      }
      if ($entity instanceof FileInterface) {
        $fileEntities[] = $entity;
      }
      if (!empty($payload['warnings'])) {
        foreach ($payload['warnings'] as $warning) {
          $warnings[] = sprintf('[%s:%s] %s', $entityType, $uuid, $warning);
        }
      }
    }

    $assetResult = $this->assetCollector->collect($fileEntities, $includePrivate);
    foreach ($assetResult['warnings'] as $warning) {
      $warnings[] = $warning;
    }
    foreach ($closure['missing'] as $row) {
      $warnings[] = sprintf(
        'Closure references missing entity %s:%s',
        $row['target_entity_type'],
        (string) ($row['target_uuid'] ?? $row['target_id'] ?? 'unknown'),
      );
    }
    foreach ($closure['cycles'] as $cycle) {
      $warnings[] = 'Dependency cycle detected: ' . implode(' -> ', $cycle['path']);
    }

    $manifest = $this->manifestBuilder->build(
      packageUuid: $packageUuid,
      roots: $roots,
      requires: $this->structuralCollector->finalize(),
      entityCount: $entityCount,
      edgeCount: count($closure['edges']),
      assetCount: count($assetResult['assets']),
      createdTimestamp: $this->time->getRequestTime(),
      createdByUuid: $operatorUuid,
      sourceSiteUuid: (string) $this->configFactory->get('system.site')->get('uuid'),
      sourceBaseUrl: $sourceBaseUrl,
      warnings: $warnings,
    );

    return [
      'manifest' => $manifest,
      'report' => [
        'package_uuid' => $packageUuid,
        'counts' => [
          'entities' => $entityCount,
          'edges' => count($closure['edges']),
          'assets' => count($assetResult['assets']),
        ],
        'warnings' => $warnings,
        'skipped' => $skipped,
      ],
    ];
  }

  /**
   * Loads an entity by UUID, returning NULL when not present.
   *
   * Trash-aware, so a soft-deleted entity is packageable. That is the
   * whole basis of deletion promotion: the entity still exists, and its
   * `deleted` timestamp travels as an ordinary field value.
   */
  private function loadEntityByUuid(string $entityType, string $uuid): ?EntityInterface {
    return $this->trashAwareLoader->loadByUuid($entityType, $uuid);
  }

  /**
   * Package-relative path for one entity payload.
   */
  private function packagePath(string $entityType, string $uuid): string {
    return sprintf('entities/%s/%s.json', $entityType, $uuid);
  }

  /**
   * Asks the caller's probe which asset digests the destination already has.
   *
   * The probe is optional and advisory. Anything it throws is swallowed and
   * downgraded to "omit nothing", because failing to shrink a package is a
   * missed optimization while failing to build one is an outage.
   *
   * @param list<\Drupal\content_graph\Package\Asset> $assets
   *   The assets collected for this package.
   * @param array<string, mixed> $options
   *   Builder options. `asset_probe` may hold a callable taking the
   *   assets.json rows and returning the sha256 digests to omit.
   *
   * @return array<string, true>
   *   The digests to skip, as a set for O(1) lookup.
   */
  private function negotiatedAssetHashes(array $assets, array $options): array {
    $probe = $options['asset_probe'] ?? NULL;
    if ($assets === [] || !is_callable($probe)) {
      return [];
    }
    $rows = array_map(static fn (Asset $a): array => $a->toManifestRow(), $assets);
    try {
      $known = $probe($rows);
    }
    catch (\Throwable) {
      return [];
    }
    $skip = [];
    foreach ((array) $known as $hash) {
      if (is_string($hash) && $hash !== '') {
        $skip[$hash] = TRUE;
      }
    }
    return $skip;
  }

}
