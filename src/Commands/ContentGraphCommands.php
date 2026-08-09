<?php

declare(strict_types=1);

namespace Drupal\content_graph\Commands;

use Drupal\content_graph\Import\ImportApplyReport;
use Drupal\content_graph\Import\ImportPlan;
use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\GraphIndexerInterface;
use Drupal\content_graph\GraphLiveIndexerInterface;
use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph\Import\Async\ImportJob;
use Drupal\content_graph\Import\Async\ImportJobStatus;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\content_graph\Import\FieldRehydratorRegistry;
use Drupal\content_graph\Import\ImportApplierInterface;
use Drupal\content_graph\Import\ImportPlannerInterface;
use Drupal\content_graph\Import\RemoteImportClientInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\ProgressBar;

/**
 * Provides Drush commands for graph indexing and inspection.
 */
final class ContentGraphCommands extends DrushCommands {

  /**
   * Constructs content graph Drush commands.
   *
   * @param \Drupal\content_graph\GraphDatabaseInterface $database
   *   The graph database gateway.
   * @param \Drupal\content_graph\GraphIndexerInterface $indexer
   *   The graph indexer.
   * @param \Drupal\content_graph\GraphTraversalInterface $traversal
   *   The graph traversal service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\content_graph\ContentGraphProviderManagerInterface $providerManager
   *   The content graph provider plugin manager.
   * @param \Drupal\content_graph\Package\ContentPackageBuilderInterface $packageBuilder
   *   The content package builder.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\content_graph\Import\ImportPlannerInterface $importPlanner
   *   The import planner.
   * @param \Drupal\content_graph\Import\ImportApplierInterface $importApplier
   *   The import applier.
   * @param \Drupal\content_graph\Import\RemoteImportClientInterface $remoteImportClient
   *   The remote import client.
   * @param \Drupal\content_graph\Import\FieldRehydratorRegistry $rehydrators
   *   The field rehydrator registry.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\content_graph\GraphLiveIndexerInterface $liveIndexer
   *   The graph live indexer.
   * @param \Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface $asyncClient
   *   The asynchronous remote import client.
   * @param \Drupal\content_graph\Import\Async\ImportJobStoreInterface $asyncJobStore
   *   The asynchronous import job store.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   Supplies the import queue for the drain command.
   * @param \Drupal\Core\Queue\QueueWorkerManagerInterface $queueWorkerManager
   *   Instantiates the import queue worker for the drain command.
   */
  public function __construct(
    private readonly GraphDatabaseInterface $database,
    private readonly GraphIndexerInterface $indexer,
    private readonly GraphTraversalInterface $traversal,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ContentGraphProviderManagerInterface $providerManager,
    private readonly ContentPackageBuilderInterface $packageBuilder,
    private readonly AccountInterface $currentUser,
    private readonly ImportPlannerInterface $importPlanner,
    private readonly ImportApplierInterface $importApplier,
    private readonly RemoteImportClientInterface $remoteImportClient,
    private readonly FieldRehydratorRegistry $rehydrators,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly GraphLiveIndexerInterface $liveIndexer,
    private readonly AsyncRemoteImportClientInterface $asyncClient,
    private readonly ImportJobStoreInterface $asyncJobStore,
    private readonly QueueFactory $queueFactory,
    private readonly QueueWorkerManagerInterface $queueWorkerManager,
  ) {
    parent::__construct();
  }

  /**
   * Rebuilds the graph projection for selected entity types.
   *
   * When --entity-types is omitted, the rebuild discovers every content entity
   * type that has at least one entity supported by a registered provider, so
   * enabling a new provider submodule and rerunning the command picks the new
   * entity types up automatically.
   *
   * By default only the rows that belong to the rebuilt entity types are
   * deleted before reindexing, so other entity types keep their existing rows.
   * Pass --truncate to wipe every graph table before reindexing.
   *
   * @param array $options
   *   Drush options. Supports entity-types as a comma-separated entity type
   *   list, batch-size as the number of entity IDs to load at once, and
   *   truncate as a flag that triggers a full graph wipe before reindex.
   */
  #[CLI\Command(name: 'content-graph:rebuild', aliases: ['cgr'])]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity types to index. Defaults to every supported content entity type.')]
  #[CLI\Option(name: 'batch-size', description: 'Number of entities to load per batch.')]
  #[CLI\Option(name: 'truncate', description: 'Wipe every graph table before reindex instead of clearing only the rebuilt entity types.')]
  #[CLI\Option(name: 'no-progress', description: 'Suppress the per-entity-type progress bar (useful for scripts).')]
  public function rebuild(
    array $options = [
      'entity-types' => '',
      'batch-size' => 100,
      'truncate' => FALSE,
      'no-progress' => FALSE,
    ],
  ): void {
    $entity_types = $this->resolveEntityTypes((string) $options['entity-types']);
    $batch_size = max(1, (int) $options['batch-size']);
    $verbose = $this->output()->isVerbose();
    $showProgress = !((bool) ($options['no-progress'] ?? FALSE)) && !$verbose && $this->output()->isDecorated();

    if ($entity_types === []) {
      $this->io()->warning('No entity types resolved. Verify that provider submodules are enabled (try `drush cgp`) and run `drush cr`.');
      return;
    }

    if ($options['truncate']) {
      $this->database->truncate();
    }
    else {
      foreach ($entity_types as $entity_type) {
        $this->clearEntityType($entity_type);
      }
    }

    $total = 0;
    $failures = 0;
    foreach ($entity_types as $entity_type) {
      $storage = $this->entityTypeManager->getStorage($entity_type);
      $query = $storage->getQuery()->accessCheck(FALSE);
      if ($id_key = $storage->getEntityType()->getKey('id')) {
        $query->sort($id_key);
      }
      $ids = $query->execute();
      $bar = NULL;
      if ($showProgress && $ids !== []) {
        $bar = new ProgressBar($this->output(), count($ids));
        $bar->setFormat(sprintf('  %s: %%current%%/%%max%% [%%bar%%] %%percent:3s%%%%', $entity_type));
        $bar->start();
      }
      foreach (array_chunk($ids, $batch_size) as $chunk) {
        foreach ($storage->loadMultiple($chunk) as $entity) {
          try {
            $total += $this->indexer->indexKnownRevisions($entity);
            if ($verbose) {
              $this->output()->writeln(sprintf(
                '  %s:%s — %s',
                $entity_type,
                (string) $entity->uuid(),
                (string) $entity->label(),
              ));
            }
            if ($bar !== NULL) {
              $bar->advance();
            }
          }
          catch (\Throwable $exception) {
            $failures++;
            // Drush's logger is PSR-3 — placeholders are {name},
            // NOT Drupal's @name translation style. Using @ here
            // makes the substitution silently fail and the operator
            // loses every exception message to a literal template
            // dump in the log.
            $this->logger()->error('Failed to index {type} {id}: {message}', [
              'type' => $entity_type,
              'id' => (string) $entity->id(),
              'message' => $exception->getMessage(),
            ]);
            if ($bar !== NULL) {
              $bar->advance();
            }
          }
        }
        // Bound entity static cache growth so rebuild stays cheap on very
        // large tables.
        $storage->resetCache();
      }
      if ($bar !== NULL) {
        $bar->finish();
        $this->output()->writeln('');
      }
      $this->io()->writeln(sprintf('Indexed %s %s entities.', count($ids), $entity_type));
    }

    if ($failures > 0) {
      $this->io()->warning(sprintf('Skipped %s entities due to errors. See logs for details.', $failures));
    }
    $this->io()->success(sprintf('Content graph rebuild complete. Indexed %s entities.', $total));

    $gaps = $this->surveyMissingFieldRehydrators();
    if ($gaps !== []) {
      $lines = [];
      foreach ($gaps as $gap) {
        $lines[] = sprintf(
          '- %s field type → enable %s',
          $gap['field_type'],
          $gap['suggested_submodule'],
        );
      }
      $this->io()->note(sprintf(
        "Some field types on this site need a content_graph submodule to round-trip correctly. Packages will export the entities but imports will silently drop these field values:\n%s\n\nNon-enforcing hint — governance decision is yours.",
        implode("\n", $lines),
      ));
    }
  }

  /**
   * Surveys field types that have entities on the site but no rehydrator.
   *
   * Some field types carry portable identifiers that require a
   * rehydrator to translate back to runtime values on import (e.g.
   * `entity_reference_revisions` items hold UUIDs that need lookup +
   * revision-id resolution). When a site uses such a field type but the
   * corresponding submodule isn't enabled, the import side silently
   * drops field values — exports still ship the data, but it can't be
   * applied.
   *
   * Reports each gap with the suggested submodule. Non-enforcing: the
   * operator decides whether to enable the submodule.
   *
   * @return list<array{field_type: string, suggested_submodule: string}>
   *   A list of gaps, each with the affected field type and the submodule that
   *   ships its rehydrator.
   */
  private function surveyMissingFieldRehydrators(): array {
    // Field types that need a rehydrator to round-trip correctly,
    // mapped to the submodule that ships their rehydrator.
    $required = [
      'entity_reference_revisions' => 'content_graph_paragraphs',
      'layout_section' => 'content_graph_layout_builder',
    ];
    $gaps = [];
    foreach ($required as $fieldType => $submodule) {
      if ($this->rehydrators->rehydratorFor($fieldType) !== NULL) {
        continue;
      }
      if (!$this->siteUsesFieldType($fieldType)) {
        continue;
      }
      $gaps[] = ['field_type' => $fieldType, 'suggested_submodule' => $submodule];
    }
    return $gaps;
  }

  /**
   * Checks whether any bundle on the site uses the given field type.
   */
  private function siteUsesFieldType(string $fieldType): bool {
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $definition) {
      if (!$definition->entityClassImplements(ContentEntityInterface::class)) {
        continue;
      }
      $bundles = $this->entityFieldManager->getFieldMap()[$entity_type_id] ?? [];
      foreach ($bundles as $info) {
        if (($info['type'] ?? NULL) === $fieldType) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Lists every registered content graph provider plugin.
   *
   * Useful when missing dependencies appear in the preview: if the provider
   * for the missing entity type is absent here, its submodule is either not
   * enabled or the plugin cache is stale.
   */
  #[CLI\Command(name: 'content-graph:providers', aliases: ['cgp'])]
  public function providers(): void {
    $definitions = $this->providerManager->getSortedDefinitions();
    if ($definitions === []) {
      $this->io()->warning('No content graph providers are registered. Try `drush cr`.');
      return;
    }

    $rows = [];
    foreach ($definitions as $definition) {
      $rows[] = [
        (string) ($definition['id'] ?? ''),
        (int) ($definition['priority'] ?? 0),
        (string) ($definition['class'] ?? ''),
        (string) ($definition['provider'] ?? ''),
      ];
    }
    $this->io()->table(['ID', 'Priority', 'Class', 'Module'], $rows);
  }

  /**
   * Diagnoses why entity types are or are not appearing in the content graph.
   *
   * Reports the registered provider plugins, then walks every content entity
   * type and reports whether a sample entity is provider-supported and how
   * many rows currently exist in content_graph_entity for that type.
   */
  #[CLI\Command(name: 'content-graph:debug', aliases: ['cgdbg'])]
  public function debug(): void {
    $this->io()->section('Registered providers');
    $definitions = $this->providerManager->getSortedDefinitions();
    if ($definitions === []) {
      $this->io()->warning('No providers are registered. Run `drush cr` and confirm provider submodules are enabled.');
    }
    else {
      $rows = [];
      foreach ($definitions as $id => $definition) {
        $rows[] = [
          (string) $id,
          (int) ($definition['priority'] ?? 0),
          (string) ($definition['provider'] ?? ''),
          (string) ($definition['class'] ?? ''),
        ];
      }
      $this->io()->table(['ID', 'Priority', 'Module', 'Class'], $rows);
    }

    $this->io()->section('Entity type support probe');
    $connection = $this->database->connection();
    $rows = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $definition) {
      if (!$definition->entityClassImplements(ContentEntityInterface::class)) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      $ids = $storage->getQuery()->accessCheck(FALSE)->range(0, 1)->execute();
      $sample_id = $ids !== [] ? (string) reset($ids) : '';
      $sample = $sample_id !== '' ? $storage->load($sample_id) : NULL;
      $supports = $sample instanceof EntityInterface ? $this->indexer->supports($sample) : FALSE;
      $row_count = (int) $connection->select('content_graph_entity', 'e')
        ->condition('entity_type', $entity_type_id)
        ->countQuery()
        ->execute()
        ->fetchField();
      $rows[] = [
        $entity_type_id,
        $sample_id !== '' ? $sample_id : '(none)',
        $supports ? 'TRUE' : 'FALSE',
        (string) $row_count,
      ];
    }
    $this->io()->table(['Entity type', 'Sample ID', 'Supports', 'Indexed rows'], $rows);
  }

  /**
   * Backfills one entity type by indexing every existing entity now.
   *
   * Use this when a provider submodule was enabled before its install hook
   * shipped and its entities never made it into the graph projection.
   *
   * @param string $entity_type
   *   The entity type ID to backfill.
   */
  #[CLI\Command(name: 'content-graph:backfill', aliases: ['cgbf'])]
  #[CLI\Argument(name: 'entity_type', description: 'The Drupal entity type ID to backfill.')]
  public function backfill(string $entity_type): void {
    if (!$this->entityTypeManager->hasDefinition($entity_type)) {
      throw new \InvalidArgumentException(sprintf('Unknown entity type %s.', $entity_type));
    }
    $this->providerManager->clearCachedDefinitions();
    $storage = $this->entityTypeManager->getStorage($entity_type);
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $count = 0;
    foreach (array_chunk($ids, 100) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $entity) {
        $count += $this->indexer->indexKnownRevisions($entity);
      }
    }
    $this->io()->success(sprintf('Backfilled %s %s entities.', $count, $entity_type));
  }

  /**
   * Indexes one entity and all revisions discoverable through public APIs.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $id
   *   The entity UUID or local entity ID.
   * @param array $options
   *   Drush options. Supports closure as a flag that also indexes every entity
   *   reachable via outgoing edges, and current-only as a flag that limits the
   *   closure walk to the default revision of each visited entity.
   */
  #[CLI\Command(name: 'content-graph:index', aliases: ['cgi'])]
  #[CLI\Argument(name: 'entity_type', description: 'The Drupal entity type ID.')]
  #[CLI\Argument(name: 'id', description: 'An entity UUID or Drupal ID.')]
  #[CLI\Option(name: 'closure', description: 'Also index every entity reachable from this one via outgoing edges. Use when you need a single node + its paragraphs/media/users indexed without running a full cgr.')]
  #[CLI\Option(name: 'current-only', description: 'With --closure: index only the default (current) revision of each visited entity instead of every known revision. Drops the indexing time dramatically on revision-heavy content trees when you only need to round-trip the current content.')]
  public function index(string $entity_type, string $id, array $options = ['closure' => FALSE, 'current-only' => FALSE]): void {
    $entity = $this->loadEntity($entity_type, $id);
    if (!$entity) {
      throw new \InvalidArgumentException(sprintf('Unable to load %s %s.', $entity_type, $id));
    }
    if (!empty($options['closure'])) {
      $currentOnly = !empty($options['current-only']);
      $counts = $this->liveIndexer->indexDependencyClosure($entity, 50, $currentOnly);
      $this->io()->success(sprintf(
        'Indexed closure of %s:%s — %d %s indexed, %d skipped.',
        $entity_type,
        $entity->uuid(),
        $counts['indexed'] ?? 0,
        $currentOnly ? 'entities' : 'revisions',
        $counts['skipped'] ?? 0,
      ));
      return;
    }
    $this->indexer->indexKnownRevisions($entity);
    $this->io()->success(sprintf('Indexed %s:%s.', $entity_type, $entity->uuid()));
  }

  /**
   * Prints the outgoing dependency closure for one entity.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $id
   *   The entity UUID or local entity ID.
   */
  #[CLI\Command(name: 'content-graph:dependencies', aliases: ['cgd'])]
  #[CLI\Argument(name: 'entity_type', description: 'The Drupal entity type ID.')]
  #[CLI\Argument(name: 'id', description: 'An entity UUID or Drupal ID.')]
  public function dependencies(string $entity_type, string $id): void {
    $entity = $this->loadEntity($entity_type, $id);
    if (!$entity) {
      throw new \InvalidArgumentException(sprintf('Unable to load %s %s.', $entity_type, $id));
    }
    $closure = $this->traversal->dependencyClosure([['entity_type' => $entity_type, 'uuid' => $entity->uuid()]]);
    $this->io()->writeln('Root: ' . $entity_type . ':' . $entity->uuid());
    $this->io()->writeln('Entities:');
    foreach ($closure['entities'] as $row) {
      $this->io()->writeln('- ' . $row['entity_type'] . ':' . $row['uuid']);
    }
    $this->io()->writeln('Missing:');
    foreach ($closure['missing'] as $row) {
      $this->io()->writeln('- ' . $row['target_entity_type'] . ':' . ($row['target_uuid'] ?? $row['target_id'] ?? 'unknown'));
    }
    $this->io()->writeln('Cycles:');
    foreach ($closure['cycles'] as $row) {
      $this->io()->writeln('- ' . implode(' -> ', $row['path']));
    }
  }

  /**
   * Prints a deterministic JSON export preview for one entity.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $id
   *   The entity UUID or local entity ID.
   * @param array $options
   *   Drush options. The format option is reserved for future output formats.
   */
  #[CLI\Command(name: 'content-graph:export-preview', aliases: ['cgep'])]
  #[CLI\Argument(name: 'entity_type', description: 'The Drupal entity type ID.')]
  #[CLI\Argument(name: 'id', description: 'An entity UUID or Drupal ID.')]
  #[CLI\Option(name: 'format', description: 'Output format. Only json is currently supported.')]
  public function exportPreview(string $entity_type, string $id, array $options = ['format' => 'json']): void {
    $entity = $this->loadEntity($entity_type, $id);
    if (!$entity) {
      throw new \InvalidArgumentException(sprintf('Unable to load %s %s.', $entity_type, $id));
    }
    $closure = $this->traversal->dependencyClosure([['entity_type' => $entity_type, 'uuid' => $entity->uuid()]]);
    $preview = [
      'schema' => 'drupal-content-graph-preview/v1',
      'roots' => [['entity_type' => $entity_type, 'uuid' => $entity->uuid()]],
      'entities' => $closure['entities'],
      'edges' => $closure['edges'],
      'assets' => [],
      'missing' => $closure['missing'],
      'warnings' => [],
    ];
    $this->io()->writeln(json_encode($preview, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
  }

  /**
   * Previews the package that would be built from one or more root entities.
   *
   * Runs the full assembly pipeline (closure walk, provider serialization,
   * asset collection, structural requires, manifest) without writing a zip.
   * Useful for dry runs and for inspecting the requires block before
   * shipping a package to a different environment.
   *
   * @param string $roots
   *   Comma-separated root selectors as `entity_type:uuid` pairs. Example:
   *   `node:abc-uuid,node:def-uuid`.
   * @param array $options
   *   Drush options.
   */
  #[CLI\Command(name: 'content-graph:package-preview', aliases: ['cgpp'])]
  #[CLI\Argument(name: 'roots', description: 'Comma-separated root selectors as entity_type:uuid pairs. Optional when --all or --entity-types is set.')]
  #[CLI\Option(name: 'all', description: 'Preview a package containing every entity in the graph projection. Bypasses traversal; ignores roots.')]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity type IDs for bulk preview. Implies bulk mode; ignores roots.')]
  #[CLI\Option(name: 'include-private', description: 'Include private:// scheme file bytes in the preview asset count.')]
  public function packagePreview(
    string $roots = '',
    array $options = [
      'all' => FALSE,
      'entity-types' => '',
      'include-private' => FALSE,
    ],
  ): void {
    $opts = ['include_private' => (bool) $options['include-private']];
    [$bulkRequested, $entityTypes] = $this->resolveBulkMode($options);
    if ($bulkRequested) {
      $preview = $this->packageBuilder->previewBulk(
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }
    else {
      $root_specs = $this->parseRootSelectors($roots);
      $preview = $this->packageBuilder->preview(
        roots: $root_specs,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }
    $this->io()->writeln(json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  }

  /**
   * Builds a promotion package zip from one or more root entities.
   *
   * The output zip is written atomically: on success the file appears at
   * --output; on failure the destination is untouched and a partial file
   * is removed.
   *
   * @param string $roots
   *   Comma-separated root selectors as `entity_type:uuid` pairs.
   * @param array $options
   *   Drush options.
   */
  #[CLI\Command(name: 'content-graph:export-package', aliases: ['cgxp'])]
  #[CLI\Argument(name: 'roots', description: 'Comma-separated root selectors as entity_type:uuid pairs. Optional when --all or --entity-types is set.')]
  #[CLI\Option(name: 'output', description: 'Absolute path to write the package zip to. Required unless --chunk-size is set.')]
  #[CLI\Option(name: 'all', description: 'Export every entity in the graph projection. Bypasses traversal; ignores roots.')]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity type IDs to bulk-export. Implies bulk mode; ignores roots.')]
  #[CLI\Option(name: 'chunk-size', description: 'Soft cap on entities per chunk for bulk exports. The cluster-aware chunker keeps every cluster intact even when that pushes a chunk over the cap. Requires bulk mode and --output-dir.')]
  #[CLI\Option(name: 'output-dir', description: 'Directory to write chunked packages (pkg-0001.zip, ...). Required when --chunk-size is set.')]
  #[CLI\Option(name: 'chunk-cluster-report', description: 'After chunking, print a per-chunk size + oversized summary to stderr. Useful for sizing decisions on big exports.')]
  #[CLI\Option(name: 'include-private', description: 'Include private:// scheme file bytes in the package.')]
  #[CLI\Option(name: 'no-progress', description: 'Suppress the per-entity progress bar (useful for scripts).')]
  public function exportPackage(
    string $roots = '',
    array $options = [
      'output' => '',
      'all' => FALSE,
      'entity-types' => '',
      'chunk-size' => 0,
      'output-dir' => '',
      'chunk-cluster-report' => FALSE,
      'include-private' => FALSE,
      'no-progress' => FALSE,
    ],
  ): void {
    $opts = ['include_private' => (bool) $options['include-private']];
    [$bulkRequested, $entityTypes] = $this->resolveBulkMode($options);
    $chunkSize = (int) ($options['chunk-size'] ?? 0);
    $verbose = $this->output()->isVerbose();
    // -v supersedes the bar: per-entity lines + bar at once is too noisy.
    $showProgress = !((bool) ($options['no-progress'] ?? FALSE)) && !$verbose;

    if ($chunkSize > 0) {
      if (!$bulkRequested) {
        throw new \InvalidArgumentException('--chunk-size requires bulk mode (--all or --entity-types).');
      }
      $outputDir = (string) $options['output-dir'];
      if ($outputDir === '') {
        throw new \InvalidArgumentException('--chunk-size requires --output-dir.');
      }
      $result = $this->packageBuilder->buildChunked(
        outputDir: $outputDir,
        chunkSize: $chunkSize,
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
        progress: $this->resolveProgressCallback('chunk', $showProgress, $verbose),
      );
      $oversized = (int) ($result['totals']['oversized'] ?? 0);
      $this->io()->success(sprintf(
        'Wrote %d chunk(s) to %s (entities: %d, edges: %d, assets: %d, warnings: %d, skipped: %d, oversized: %d)',
        count($result['chunks']),
        $outputDir,
        $result['totals']['entities'],
        $result['totals']['edges'],
        $result['totals']['assets'],
        $result['totals']['warnings'],
        $result['totals']['skipped'],
        $oversized,
      ));
      foreach ($result['chunks'] as $report) {
        $this->io()->writeln(sprintf(
          ' - %s (entities: %d, assets: %d)',
          $report['output_path'],
          $report['counts']['entities'],
          $report['counts']['assets'],
        ));
      }
      if ($oversized > 0) {
        $this->io()->warning(sprintf(
          '%d chunk(s) exceeded the configured --chunk-size of %d because a single cluster was larger than the cap. Chunks ship intact to preserve data fidelity — bump --chunk-size or partition manually by picking smaller root selectors if a tighter cap matters.',
          $oversized,
          $chunkSize,
        ));
      }
      if ((bool) ($options['chunk-cluster-report'] ?? FALSE)) {
        $this->renderClusterReport($result['chunks'], $chunkSize);
      }
      return;
    }

    $output = (string) $options['output'];
    if ($output === '') {
      throw new \InvalidArgumentException('The --output option is required (or use --chunk-size with --output-dir for chunked mode).');
    }
    $directory = dirname($output);
    if (!is_dir($directory) || !is_writable($directory)) {
      throw new \InvalidArgumentException(sprintf('Output directory %s is missing or not writable.', $directory));
    }
    if ($bulkRequested) {
      $report = $this->packageBuilder->buildBulk(
        outputPath: $output,
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
        progress: $this->resolveProgressCallback('package', $showProgress, $verbose),
      );
    }
    else {
      $root_specs = $this->parseRootSelectors($roots);
      $report = $this->packageBuilder->build(
        roots: $root_specs,
        outputPath: $output,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
        progress: $this->resolveProgressCallback('package', $showProgress, $verbose),
      );
    }
    $this->io()->success(sprintf(
      'Wrote package %s (entities: %d, edges: %d, assets: %d) to %s',
      $report['package_uuid'],
      $report['counts']['entities'],
      $report['counts']['edges'],
      $report['counts']['assets'],
      $report['output_path'],
    ));
    if (!empty($report['warnings'])) {
      $this->io()->warning(sprintf('%d warning(s):', count($report['warnings'])));
      foreach ($report['warnings'] as $warning) {
        $this->io()->writeln(' - ' . $warning);
      }
    }
    if (!empty($report['skipped'])) {
      $this->io()->note(sprintf('Skipped %d entity(s):', count($report['skipped'])));
      foreach ($report['skipped'] as $skip) {
        $this->io()->writeln(sprintf(' - %s:%s (%s)', $skip['entity_type'], $skip['uuid'], $skip['reason']));
      }
    }
  }

  /**
   * Dry-runs a package import against the current site.
   *
   * Runs the full planner (validate, preflight, per-entity hash compare)
   * without writing to the target. Prints a per-status summary table by
   * default; pass --format=json for machine-readable output, -v for
   * per-item lines.
   *
   * @param string $package
   *   Absolute filesystem path to a promotion package zip.
   * @param array $options
   *   Drush options.
   */
  #[CLI\Command(name: 'content-graph:import-plan', aliases: ['cgip'])]
  #[CLI\Argument(name: 'package', description: 'Absolute path to a promotion package zip.')]
  #[CLI\Option(name: 'format', description: 'Output format: table (default) or json.')]
  public function importPlan(string $package, array $options = ['format' => 'table']): int {
    if (!is_file($package)) {
      throw new \InvalidArgumentException(sprintf('Package not found at %s.', $package));
    }
    $plan = $this->importPlanner->plan($package);

    if (($options['format'] ?? 'table') === 'json') {
      $this->io()->writeln(json_encode($plan->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
      return $plan->canApply() ? 0 : 1;
    }

    $this->renderPlanTable($plan);
    return $plan->canApply() ? 0 : 1;
  }

  /**
   * Renders a plan as a human-readable summary.
   */
  private function renderPlanTable(ImportPlan $plan): void {
    $this->io()->writeln(sprintf('Package: %s', $plan->packageUuid ?: '(unknown)'));
    $this->io()->writeln(sprintf('Apply-safe: %s', $plan->canApply() ? 'yes' : 'no'));

    $this->io()->writeln('');
    $this->io()->writeln('Counts by status:');
    foreach ($plan->countsByStatus() as $status => $count) {
      $this->io()->writeln(sprintf('  %-25s %d', $status . ':', $count));
    }

    $this->io()->writeln('');
    $this->io()->writeln(sprintf('Validation: %s', $plan->validation['valid'] ? 'passed' : 'failed'));
    foreach ($plan->validation['errors'] as $error) {
      $this->io()->writeln('  ERROR: ' . $error);
    }
    foreach ($plan->validation['warnings'] as $warning) {
      $this->io()->writeln('  WARN:  ' . $warning);
    }

    $this->io()->writeln('');
    $this->io()->writeln(sprintf('Preflight: %s (%d findings)', $plan->preflight['passed'] ? 'passed' : 'failed', count($plan->preflight['findings'])));
    foreach ($plan->preflight['findings'] as $finding) {
      $this->io()->writeln(sprintf('  %s: %s', $finding['code'], $finding['message']));
    }

    if ($this->output()->isVerbose() && $plan->items !== []) {
      $this->io()->writeln('');
      $this->io()->writeln('Items:');
      foreach ($plan->items as $item) {
        $this->io()->writeln(sprintf(
          '  [%-20s] %s:%s%s',
          $item->status->value,
          $item->entityType,
          $item->uuid,
          $item->reason !== NULL ? ' — ' . $item->reason : '',
        ));
      }
    }

    // Conflicts always show their differences, verbose or not. A conflict
    // blocks the whole package, so it is the one status an operator has to
    // act on — and "which fields, holding what" is the difference between a
    // decision and a guess.
    $this->renderConflictDiffs($plan);
  }

  /**
   * Prints the field-level differences behind each conflict.
   */
  private function renderConflictDiffs(ImportPlan $plan): void {
    $conflicts = array_filter(
      $plan->items,
      static fn (ImportPlanItem $item): bool => $item->status === PlanItemStatus::Conflict,
    );

    if ($conflicts === []) {
      return;
    }

    foreach ($conflicts as $item) {
      $this->io()->writeln('');
      $this->io()->writeln(sprintf('Conflict: %s:%s', $item->entityType, $item->uuid));

      $diff = $item->detail['diff'] ?? [];

      if (!is_array($diff) || $diff === []) {
        $this->io()->writeln('  (no field differences recorded)');
        continue;
      }

      $rows = [];

      foreach ($diff as $entry) {
        $rows[] = [
          $entry['field'] ?? '?',
          $entry['kind'] ?? '?',
          // Marked, because a difference outside the hash did not cause
          // the conflict and is noise when deciding what to do about it.
          empty($entry['affects_hash']) ? '' : 'yes',
          !empty($entry['redacted']) ? '(redacted, not compared)' : (string) ($entry['packaged'] ?? ''),
          !empty($entry['redacted']) ? '(redacted, not compared)' : (string) ($entry['target'] ?? ''),
        ];
      }

      $this->io()->table(['Field', 'Change', 'In hash', 'Incoming', 'Here'], $rows);
    }
  }

  /**
   * Applies a promotion package onto this site.
   *
   * Runs the full pipeline (plan -> verify applyable -> write entities in
   * topological order -> record audit log). Refuses to run unless the
   * underlying plan canApply()=TRUE. Use --dry-run to inspect what would
   * happen without writing — equivalent to cgip but with the same flag
   * surface as the apply form so scripts can swap them.
   *
   * @param string $package
   *   Absolute filesystem path to a promotion package zip.
   * @param array $options
   *   Drush options.
   */
  #[CLI\Command(name: 'content-graph:import-apply', aliases: ['cgia'])]
  #[CLI\Argument(name: 'package', description: 'Absolute path to a promotion package zip.')]
  #[CLI\Option(name: 'dry-run', description: 'Run the planner only; never write to the target. Equivalent to cgip.')]
  #[CLI\Option(name: 'no-progress', description: 'Suppress the per-entity progress bar (useful for scripts).')]
  #[CLI\Option(name: 'no-rollback', description: 'Do not roll back on partial failure. Leaves applied entities and asset bytes in place.')]
  #[CLI\Option(name: 'remote', description: 'Push the package to a remote site instead of applying locally. Value is the base URL (e.g. https://target.example.com).')]
  #[CLI\Option(name: 'user', description: 'Basic auth username for the --remote endpoint.')]
  #[CLI\Option(name: 'password', description: 'Basic auth password for the --remote endpoint. For scripts prefer the CONTENT_GRAPH_REMOTE_PASSWORD env var.')]
  #[CLI\Option(name: 'remote-timeout', description: 'HTTP timeout in seconds when pushing remotely. Default 600.')]
  #[CLI\Option(name: 'async', description: 'With --remote: push to /content-graph/import-async (queued apply). Returns the job_uuid + status_token immediately. Survives HTTP / PHP timeouts that would block the sync endpoint.')]
  #[CLI\Option(name: 'wait', description: 'With --async: poll the status endpoint until the job reaches a terminal state. Exit 0 on completed, 1 on failed.')]
  #[CLI\Option(name: 'poll-interval', description: 'With --async --wait: seconds between status polls. Default 5.')]
  #[CLI\Option(name: 'request-id', description: 'With --async: optional client-supplied idempotency key. Identical request_id values resolve to the same job_uuid (POST-side dedup).')]
  #[CLI\Option(name: 'note', description: 'With --async: optional human-readable note attached to the job row for the admin/status view.')]
  public function importApply(
    string $package,
    array $options = [
      'dry-run' => FALSE,
      'no-progress' => FALSE,
      'no-rollback' => FALSE,
      'remote' => '',
      'user' => '',
      'password' => '',
      'remote-timeout' => 600,
      'async' => FALSE,
      'wait' => FALSE,
      'poll-interval' => 5,
      'request-id' => '',
      'note' => '',
    ],
  ): int {
    if (!is_file($package)) {
      throw new \InvalidArgumentException(sprintf('Package not found at %s.', $package));
    }

    if ((bool) ($options['dry-run'] ?? FALSE)) {
      $plan = $this->importPlanner->plan($package);
      $this->renderPlanTable($plan);
      return $plan->canApply() ? 0 : 1;
    }

    $remote = (string) ($options['remote'] ?? '');
    if ($remote !== '') {
      if (!empty($options['async'])) {
        return $this->pushRemoteAsync($package, $remote, $options);
      }
      return $this->pushRemote($package, $remote, $options);
    }

    $verbose = $this->output()->isVerbose();
    $showProgress = !((bool) ($options['no-progress'] ?? FALSE)) && !$verbose;
    $progress = $this->resolveProgressCallback('apply', $showProgress, $verbose);

    $report = $this->importApplier->apply(
      packagePath: $package,
      operatorUuid: $this->operatorUuid(),
      progress: $progress,
      rollbackOnFailure: !((bool) ($options['no-rollback'] ?? FALSE)),
    );

    return $this->renderApplyReport($report);
  }

  /**
   * Pushes a package to a remote site over HTTP and prints the response.
   */
  private function pushRemote(string $packagePath, string $remoteBaseUrl, array $options): int {
    $username = (string) ($options['user'] ?? '');
    if ($username === '') {
      throw new \InvalidArgumentException('--remote requires --user.');
    }
    $password = (string) ($options['password'] ?? '');
    if ($password === '' && getenv('CONTENT_GRAPH_REMOTE_PASSWORD') !== FALSE) {
      $password = (string) getenv('CONTENT_GRAPH_REMOTE_PASSWORD');
    }
    if ($password === '') {
      throw new \InvalidArgumentException('--remote requires --password or the CONTENT_GRAPH_REMOTE_PASSWORD env var.');
    }

    try {
      $result = $this->remoteImportClient->push(
        packagePath: $packagePath,
        remoteBaseUrl: $remoteBaseUrl,
        username: $username,
        password: $password,
        rollbackOnFailure: !((bool) ($options['no-rollback'] ?? FALSE)),
        timeoutSeconds: (float) ($options['remote-timeout'] ?? 600),
      );
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Remote push failed: %s', $e->getMessage()));
      return 1;
    }

    $report = $result['report'];
    $status = $result['http_status'];
    $this->io()->writeln(sprintf('Remote: %s (HTTP %d)', rtrim($remoteBaseUrl, '/') . '/content-graph/import', $status));
    if (isset($report['counts'])) {
      $counts = $report['counts'];
      $this->io()->writeln(sprintf(
        'Remote report: created=%d revised=%d skipped=%d failed=%d rolled_back=%s',
        $counts['created'] ?? 0,
        $counts['revised'] ?? 0,
        $counts['skipped'] ?? 0,
        $counts['failed'] ?? 0,
        !empty($report['rolled_back']) ? 'yes' : 'no',
      ));
    }
    if (!empty($report['abort_reason'])) {
      $this->io()->warning($report['abort_reason']);
    }
    return ($status >= 200 && $status < 300) ? 0 : 1;
  }

  /**
   * Renders an apply report and returns the appropriate exit code.
   */
  private function renderApplyReport(ImportApplyReport $report): int {
    if (!$report->started) {
      $this->io()->error(sprintf('Apply refused: %s', $report->abortReason ?? 'unknown reason'));
      return 1;
    }
    $counts = $report->countsBySuccess();
    if ($report->completed) {
      $this->io()->success(sprintf(
        'Applied package %s (created: %d, revised: %d, skipped: %d)',
        $report->packageUuid,
        $counts['created'],
        $counts['revised'],
        $counts['skipped'],
      ));
    }
    else {
      $rollbackNote = $report->rolledBack ? ' Changes were rolled back.' : ' Changes left in place (--no-rollback).';
      $this->io()->warning(sprintf(
        'Apply did not complete (created: %d, revised: %d, skipped: %d, failed: %d).%s %s',
        $counts['created'],
        $counts['revised'],
        $counts['skipped'],
        $counts['failed'],
        $rollbackNote,
        $report->abortReason ?? '',
      ));
    }
    if ($report->warnings !== []) {
      $this->io()->writeln(sprintf('%d warning(s):', count($report->warnings)));
      foreach ($report->warnings as $w) {
        $this->io()->writeln('  - ' . $w);
      }
    }
    return $report->completed ? 0 : 1;
  }

  /**
   * Renders a table summarizing per-chunk sizes and the soft cap.
   *
   * Driven by the --chunk-cluster-report option on cgxp.
   *
   * @param list<array> $chunks
   *   Per-chunk reports from buildChunked()['chunks'].
   * @param int $chunkSize
   *   The soft cap that was requested.
   */
  private function renderClusterReport(array $chunks, int $chunkSize): void {
    $this->io()->section(sprintf('Per-chunk cluster report (soft cap: %d entities)', $chunkSize));
    $rows = [];
    foreach ($chunks as $idx => $report) {
      $count = (int) ($report['counts']['entities'] ?? 0);
      $rows[] = [
        sprintf('pkg-%04d', $idx + 1),
        (string) $count,
        $count > $chunkSize ? sprintf('+%d', $count - $chunkSize) : '',
        (string) ($report['counts']['edges'] ?? 0),
        (string) ($report['counts']['assets'] ?? 0),
      ];
    }
    $this->io()->table(
      ['Chunk', 'Entities', 'Over cap', 'Edges', 'Assets'],
      $rows,
    );
  }

  /**
   * Resolves --all / --entity-types into [bulkRequested, ?entityTypes].
   *
   * @return array{0: bool, 1: list<string>|null}
   *   A tuple of the bulk-requested flag and the resolved entity type list, or
   *   NULL when no explicit list was requested.
   */
  private function resolveBulkMode(array $options): array {
    $rawTypes = trim((string) ($options['entity-types'] ?? ''));
    $types = $rawTypes === ''
      ? []
      : array_values(array_filter(array_map('trim', explode(',', $rawTypes))));
    $all = (bool) ($options['all'] ?? FALSE);
    if (!$all && $types === []) {
      return [FALSE, NULL];
    }
    if ($all && $types !== []) {
      throw new \InvalidArgumentException('Use either --all or --entity-types, not both.');
    }
    return [TRUE, $types === [] ? NULL : $types];
  }

  /**
   * Parses comma-separated `entity_type:uuid` selectors into root arrays.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   A list of root selectors, each with the entity type and UUID.
   */
  private function parseRootSelectors(string $raw): array {
    $roots = [];
    foreach (array_filter(array_map('trim', explode(',', $raw))) as $pair) {
      $parts = explode(':', $pair, 2);
      if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        throw new \InvalidArgumentException(sprintf('Invalid root selector "%s"; expected entity_type:uuid.', $pair));
      }
      $roots[] = ['entity_type' => $parts[0], 'uuid' => $parts[1]];
    }
    if ($roots === []) {
      throw new \InvalidArgumentException('At least one root selector is required.');
    }
    return $roots;
  }

  /**
   * Picks the right progress callback for the operator's flag combination.
   *
   * Verbose mode wins: when -v is set, the bar is suppressed and each
   * entity is printed as it streams. Otherwise the bar runs unless
   * --no-progress is set or the output stream is not a TTY.
   */
  private function resolveProgressCallback(string $scope, bool $showProgress, bool $verbose): ?callable {
    if ($verbose) {
      return $this->makeVerboseCallback();
    }
    return $showProgress ? $this->makeProgressCallback($scope) : NULL;
  }

  /**
   * Returns a callback that prints one line per entity being processed.
   *
   * Designed for diagnostic runs where operators want to see exactly which
   * entity is in flight (e.g., to identify the slow / failing one).
   */
  private function makeVerboseCallback(): callable {
    $output = $this->output();
    return function (int $processed, ?int $total, ?array $row = NULL) use ($output): void {
      if ($row === NULL) {
        return;
      }
      $progress = $total !== NULL ? sprintf('%d/%d', $processed, $total) : (string) $processed;
      $label = isset($row['label']) && $row['label'] !== '' ? ' — ' . (string) $row['label'] : '';
      $output->writeln(sprintf(
        '  [%s] %s:%s (%s)%s',
        $progress,
        (string) $row['entity_type'],
        (string) $row['uuid'],
        (string) ($row['bundle'] ?? ''),
        $label,
      ));
    };
  }

  /**
   * Builds a progress callback that drives a Symfony ProgressBar.
   *
   * Returns NULL when the output stream is not a TTY so script invocations
   * do not flood logs with redraw escape sequences.
   *
   * @param string $scope
   *   Label shown in the progress prefix (`package` or `chunk`).
   */
  private function makeProgressCallback(string $scope): ?callable {
    $output = $this->output();
    if (!$output->isDecorated()) {
      return NULL;
    }
    $bar = NULL;
    $lastTotal = -1;
    return function (int $processed, ?int $total) use ($output, $scope, &$bar, &$lastTotal): void {
      if ($bar === NULL || $total !== $lastTotal) {
        if ($bar !== NULL) {
          $bar->finish();
          $output->writeln('');
        }
        $bar = new ProgressBar($output, (int) ($total ?? 0));
        $bar->setFormat(sprintf('  %s: %%current%%/%%max%% [%%bar%%] %%percent:3s%%%%', $scope));
        $bar->start();
        $lastTotal = $total ?? -1;
      }
      $bar->setProgress($processed);
      if ($total !== NULL && $processed >= $total) {
        $bar->finish();
        $output->writeln('');
        $bar = NULL;
      }
    };
  }

  /**
   * Returns the current user's UUID for manifest attribution, when available.
   */
  private function operatorUuid(): ?string {
    $account = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return $account instanceof EntityInterface ? (string) $account->uuid() : NULL;
  }

  /**
   * Loads an entity by UUID first, then by local entity ID.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $id
   *   The entity UUID or local entity ID.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The loaded entity, or NULL when no entity matches.
   */
  private function loadEntity(string $entity_type, string $id): ?EntityInterface {
    $storage = $this->entityTypeManager->getStorage($entity_type);
    $entities = $storage->loadByProperties(['uuid' => $id]);
    if ($entity = reset($entities)) {
      return $entity;
    }
    return $storage->load($id);
  }

  /**
   * Resolves the entity types that the rebuild command should process.
   *
   * @param string $option_value
   *   The raw --entity-types option value. An empty string triggers automatic
   *   discovery of every content entity type with a supported sample entity.
   *
   * @return string[]
   *   Entity type IDs to rebuild.
   */
  private function resolveEntityTypes(string $option_value): array {
    if ($option_value !== '') {
      return array_values(array_filter(array_map('trim', explode(',', $option_value))));
    }

    $types = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $definition) {
      if (!$definition->entityClassImplements(ContentEntityInterface::class)) {
        continue;
      }
      if ($this->probeSupport($entity_type_id)) {
        $types[] = $entity_type_id;
      }
    }
    sort($types);
    return $types;
  }

  /**
   * Determines whether at least one entity of the type is provider-supported.
   *
   * @param string $entity_type_id
   *   The entity type ID to probe.
   *
   * @return bool
   *   TRUE if a sample entity is supported by a registered provider.
   */
  private function probeSupport(string $entity_type_id): bool {
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $ids = $storage->getQuery()->accessCheck(FALSE)->range(0, 1)->execute();
    if ($ids === []) {
      return FALSE;
    }
    $sample = $storage->load((string) reset($ids));
    return $sample instanceof EntityInterface && $this->indexer->supports($sample);
  }

  /**
   * Removes existing graph rows that belong to one entity type.
   *
   * @param string $entity_type
   *   The entity type ID whose graph rows should be cleared.
   */
  private function clearEntityType(string $entity_type): void {
    $connection = $this->database->connection();
    foreach (['content_graph_entity', 'content_graph_revision'] as $table) {
      $connection->delete($table)
        ->condition('entity_type', $entity_type)
        ->execute();
    }
    $connection->delete('content_graph_edge')
      ->condition('source_entity_type', $entity_type)
      ->execute();
    if ($entity_type === 'file') {
      $connection->truncate('content_graph_asset')->execute();
    }
  }

  /**
   * Pushes a package to a remote site's async endpoint.
   *
   * Returns immediately with the job ticket when --wait is absent;
   * polls until terminal when --wait is set. Caches the
   * status_token under ~/.cg-jobs/{uuid}.json so subsequent
   * `content-graph:job-status` / `content-graph:job-cancel`
   * invocations don't need it re-specified.
   */
  private function pushRemoteAsync(string $packagePath, string $remoteBaseUrl, array $options): int {
    $username = (string) ($options['user'] ?? '');
    if ($username === '') {
      throw new \InvalidArgumentException('--remote --async requires --user.');
    }
    $password = (string) ($options['password'] ?? '');
    if ($password === '' && getenv('CONTENT_GRAPH_REMOTE_PASSWORD') !== FALSE) {
      $password = (string) getenv('CONTENT_GRAPH_REMOTE_PASSWORD');
    }
    if ($password === '') {
      throw new \InvalidArgumentException('--remote --async requires --password or the CONTENT_GRAPH_REMOTE_PASSWORD env var.');
    }

    $requestId = (string) ($options['request-id'] ?? '');
    $note = (string) ($options['note'] ?? '');

    try {
      $ticket = $this->asyncClient->postAsync(
        packagePath: $packagePath,
        remoteBaseUrl: $remoteBaseUrl,
        username: $username,
        password: $password,
        requestId: $requestId !== '' ? $requestId : NULL,
        rollbackOnFailure: !((bool) ($options['no-rollback'] ?? FALSE)),
        note: $note !== '' ? $note : NULL,
        timeoutSeconds: (float) ($options['remote-timeout'] ?? 600),
      );
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Async push failed: %s', $e->getMessage()));
      return 1;
    }

    $this->cacheAsyncTicket($remoteBaseUrl, $ticket);
    $this->io()->writeln(sprintf('Job: %s', $ticket['job_uuid']));
    $this->io()->writeln(sprintf('Status: %s', $ticket['status_url']));

    if (empty($options['wait'])) {
      $this->io()->success('Queued. Use `drush cg:job-status ' . $ticket['job_uuid'] . ' --remote=' . $remoteBaseUrl . '` to poll.');
      return 0;
    }

    return $this->pollUntilTerminal($remoteBaseUrl, $ticket['job_uuid'], $ticket['status_token'], (int) ($options['poll-interval'] ?? 5));
  }

  /**
   * Polls a remote job until terminal or timeout, prints final state.
   *
   * Returns 0 for completed terminal, 1 for failed terminal.
   */
  private function pollUntilTerminal(string $remoteBaseUrl, string $jobUuid, string $statusToken, int $pollInterval): int {
    $pollInterval = max(1, $pollInterval);
    while (TRUE) {
      try {
        $status = $this->asyncClient->getStatus($remoteBaseUrl, $jobUuid, $statusToken);
      }
      catch (\Throwable $e) {
        $this->io()->error(sprintf('Status poll failed: %s', $e->getMessage()));
        return 1;
      }
      $state = (string) ($status['status'] ?? 'unknown');
      if ($state === 'processing' && isset($status['progress'])) {
        $current = $status['progress']['current'] ?? 0;
        $total = $status['progress']['total'] ?? 0;
        $this->io()->writeln(sprintf('  processing… %d/%d', $current, $total));
      }
      elseif ($state === 'queued') {
        $this->io()->writeln('  queued…');
      }
      if (in_array($state, ['completed', 'failed'], TRUE)) {
        $this->renderRemoteJobStatus($status);
        return $state === 'completed' ? 0 : 1;
      }
      sleep($pollInterval);
    }
  }

  /**
   * Prints the local job status command's body for a given status payload.
   */
  private function renderRemoteJobStatus(array $status): void {
    $this->io()->writeln(sprintf('Status: %s', $status['status'] ?? 'unknown'));
    if (isset($status['failure_kind'])) {
      $this->io()->writeln(sprintf('Failure: %s', $status['failure_kind']));
    }
    if (isset($status['report']['counts'])) {
      $counts = $status['report']['counts'];
      $this->io()->writeln(sprintf(
        'Counts: created=%d revised=%d skipped=%d failed=%d',
        $counts['created'] ?? 0,
        $counts['revised'] ?? 0,
        $counts['skipped'] ?? 0,
        $counts['failed'] ?? 0,
      ));
    }
    if (isset($status['report']['error'])) {
      $this->io()->warning($status['report']['error']);
    }
  }

  /**
   * Caches the status_token + remote URL for a job to ~/.cg-jobs/{uuid}.json.
   *
   * Convenience for subsequent `cg:job-status` / `cg:job-cancel`
   * invocations on the source side. NOT authoritative — the
   * target's content_graph_import_job row is the source of truth.
   * File mode 0600 to match ADR 0002 §5.
   */
  private function cacheAsyncTicket(string $remoteBaseUrl, array $ticket): void {
    $home = $this->resolveHomeDirectory();
    if ($home === NULL) {
      return;
    }
    $dir = $home . '/.cg-jobs';
    if (!is_dir($dir) && !mkdir($dir, 0700, TRUE)) {
      return;
    }
    @chmod($dir, 0700);
    $file = $dir . '/' . preg_replace('/[^a-z0-9_.-]/i', '', $ticket['job_uuid'] ?? '') . '.json';
    $cache = [
      'job_uuid' => $ticket['job_uuid'] ?? '',
      'status_token' => $ticket['status_token'] ?? '',
      'remote' => $remoteBaseUrl,
      'queued_at' => $ticket['queued_at'] ?? 0,
    ];
    file_put_contents($file, json_encode($cache, JSON_PRETTY_PRINT));
    @chmod($file, 0600);
  }

  /**
   * Loads a cached ticket for a job_uuid, or NULL.
   *
   * @return array{job_uuid: string, status_token: string, remote: string}|null
   *   The cached ticket data, or NULL when no cached ticket exists.
   */
  private function loadCachedTicket(string $jobUuid): ?array {
    $home = $this->resolveHomeDirectory();
    if ($home === NULL) {
      return NULL;
    }
    $file = $home . '/.cg-jobs/' . preg_replace('/[^a-z0-9_.-]/i', '', $jobUuid) . '.json';
    if (!is_file($file)) {
      return NULL;
    }
    $raw = @file_get_contents($file);
    if ($raw === FALSE) {
      return NULL;
    }
    $decoded = json_decode($raw, TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

  /**
   * Resolves $HOME or its Windows equivalent.
   */
  private function resolveHomeDirectory(): ?string {
    $home = getenv('HOME');
    if ($home !== FALSE && $home !== '') {
      return rtrim($home, '/');
    }
    return NULL;
  }

  /**
   * Polls a remote job's status and prints its current state.
   *
   * The status_token is read from --status-token, the env var
   * CONTENT_GRAPH_STATUS_TOKEN, or the cached ticket at
   * ~/.cg-jobs/{uuid}.json (in that order).
   */
  #[CLI\Command(name: 'content-graph:job-status', aliases: ['cgjs'])]
  #[CLI\Argument(name: 'job_uuid', description: 'The job UUID returned by `cgia --async`.')]
  #[CLI\Option(name: 'remote', description: 'Base URL of the remote site. Defaults to the URL stored in the cached ticket.')]
  #[CLI\Option(name: 'status-token', description: 'The status_token returned at POST. Optional if a cached ticket exists.')]
  public function jobStatus(string $job_uuid, array $options = ['remote' => '', 'status-token' => '']): int {
    $cached = $this->loadCachedTicket($job_uuid);
    $remote = (string) ($options['remote'] ?? '') ?: (string) ($cached['remote'] ?? '');
    $token = (string) ($options['status-token'] ?? '')
      ?: (string) (getenv('CONTENT_GRAPH_STATUS_TOKEN') ?: '')
      ?: (string) ($cached['status_token'] ?? '');
    if ($remote === '' || $token === '') {
      throw new \InvalidArgumentException('Cannot resolve --remote and --status-token. Pass them explicitly or rely on the cache written by `cgia --async`.');
    }
    try {
      $status = $this->asyncClient->getStatus($remote, $job_uuid, $token);
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Status poll failed: %s', $e->getMessage()));
      return 1;
    }
    $this->renderRemoteJobStatus($status);
    return ($status['status'] ?? 'unknown') === 'failed' ? 1 : 0;
  }

  /**
   * Cancels a queued remote job (no effect on processing or terminal).
   */
  #[CLI\Command(name: 'content-graph:job-cancel', aliases: ['cgjc'])]
  #[CLI\Argument(name: 'job_uuid', description: 'The job UUID returned by `cgia --async`.')]
  #[CLI\Option(name: 'remote', description: 'Base URL of the remote site.')]
  #[CLI\Option(name: 'status-token', description: 'The status_token returned at POST.')]
  #[CLI\Option(name: 'user', description: 'Basic auth username for the remote endpoint.')]
  #[CLI\Option(name: 'password', description: 'Basic auth password (or CONTENT_GRAPH_REMOTE_PASSWORD env var).')]
  public function jobCancel(
    string $job_uuid,
    array $options = [
      'remote' => '',
      'status-token' => '',
      'user' => '',
      'password' => '',
    ],
  ): int {
    $cached = $this->loadCachedTicket($job_uuid);
    $remote = (string) ($options['remote'] ?? '') ?: (string) ($cached['remote'] ?? '');
    $token = (string) ($options['status-token'] ?? '') ?: (string) ($cached['status_token'] ?? '');
    $username = (string) ($options['user'] ?? '');
    $password = (string) ($options['password'] ?? '') ?: (string) (getenv('CONTENT_GRAPH_REMOTE_PASSWORD') ?: '');
    if ($remote === '' || $token === '' || $username === '' || $password === '') {
      throw new \InvalidArgumentException('cg:job-cancel requires --remote, --status-token, --user, --password (env var supported for password).');
    }
    try {
      $this->asyncClient->cancelJob($remote, $job_uuid, $token, $username, $password);
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Cancel failed: %s', $e->getMessage()));
      return 1;
    }
    $this->io()->success(sprintf('Cancelled %s on %s', $job_uuid, $remote));
    return 0;
  }

  /**
   * Lists local async import jobs received by THIS site.
   *
   * Read-side mirror of /admin/content/content-graph/import-jobs. For
   * remote-site listings use the target's admin UI directly — the
   * source side caches only individual job tickets.
   */
  #[CLI\Command(name: 'content-graph:jobs', aliases: ['cgj'])]
  #[CLI\Option(name: 'limit', description: 'How many recent jobs to list. Default 25.')]
  #[CLI\Option(name: 'status', description: 'Filter by status (queued|processing|completed|failed).')]
  public function jobs(array $options = ['limit' => 25, 'status' => '']): void {
    $limit = max(1, (int) ($options['limit'] ?? 25));
    $jobs = $this->asyncJobStore->listAll($limit);
    $statusFilter = (string) ($options['status'] ?? '');
    if ($statusFilter !== '') {
      $jobs = array_values(array_filter(
        $jobs,
        static fn ($j) => $j->status->value === $statusFilter,
      ));
    }
    if ($jobs === []) {
      $this->io()->writeln('No async import jobs on this site.');
      return;
    }
    $rows = [];
    foreach ($jobs as $job) {
      $rows[] = [
        $job->jobUuid,
        $job->status->value,
        $job->operatorUuid ?? '—',
        number_format($job->packageSize / 1024, 1) . ' KB',
        date('Y-m-d H:i:s', $job->receivedAt),
        $job->failureKind ?? '',
      ];
    }
    $this->io()->table(
      ['Job UUID', 'Status', 'Operator', 'Size', 'Received', 'Failure'],
      $rows,
    );
  }

  /**
   * Drains the async import queue and reports what each job did.
   *
   * `drush queue:run content_graph_import` already processes these, but
   * says only how many items it ran. When a promotion does not appear on a
   * target, the question is which job failed and why, and answering it
   * meant draining blind and then going to look.
   *
   * The queue is deliberately not on cron — see the module README — so
   * this is the supported way to run it by hand.
   */
  #[CLI\Command(name: 'content-graph:import-run', aliases: ['cgir'])]
  #[CLI\Option(name: 'limit', description: 'Maximum items to process. Default: all pending.')]
  #[CLI\Usage(name: 'drush cgir', description: 'Drain the queue and print a per-job report.')]
  public function importRun(array $options = ['limit' => 0]): int {
    $queue = $this->queueFactory->get('content_graph_import');
    $pending = (int) $queue->numberOfItems();
    if ($pending === 0) {
      $this->io()->writeln('Nothing pending in content_graph_import.');
      return 0;
    }

    $limit = max(0, (int) ($options['limit'] ?? 0));
    $worker = $this->queueWorkerManager->createInstance('content_graph_import');
    $this->io()->writeln(sprintf('Processing %d pending item(s)…', $limit > 0 ? min($limit, $pending) : $pending));

    $rows = [];
    $processed = 0;
    $failed = 0;
    while ($item = $queue->claimItem()) {
      $jobUuid = (string) ($item->data->jobUuid ?? $item->data['job_uuid'] ?? '');
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
      }
      catch (\Throwable $e) {
        // Released rather than deleted, so a transport-level failure stays
        // in the queue to be retried — the worker already marks apply
        // failures terminal in the store, so anything thrown here is the
        // other kind.
        $queue->releaseItem($item);
        $rows[] = [$jobUuid ?: '—', 'threw', '—', $this->truncate($e->getMessage(), 60)];
        $failed++;
        $processed++;
        if ($limit > 0 && $processed >= $limit) {
          break;
        }
        continue;
      }

      $job = $jobUuid !== '' ? $this->asyncJobStore->load($jobUuid) : NULL;
      if ($job === NULL) {
        // The row is gone, which for a completed job means retention
        // swept it between the apply and this read. Rare and harmless.
        $rows[] = [$jobUuid ?: '—', 'unknown', '—', 'job row not found after processing'];
      }
      else {
        $rows[] = [
          $job->jobUuid,
          $job->status->value,
          $this->summariseCounts($job),
          $job->status === ImportJobStatus::Failed
            ? $this->truncate(($job->failureKind ?? 'unknown') . ': ' . $this->reportDetail($job), 60)
            : ($job->note ?? ''),
        ];
        if ($job->status === ImportJobStatus::Failed) {
          $failed++;
        }
      }

      $processed++;
      if ($limit > 0 && $processed >= $limit) {
        break;
      }
    }

    $this->io()->table(['Job UUID', 'Status', 'Applied', 'Detail'], $rows);

    $remaining = (int) $queue->numberOfItems();
    if ($failed > 0) {
      $this->io()->warning(sprintf('%d of %d job(s) failed. See `drush cgj --status=failed` for the full report.', $failed, $processed));
    }
    else {
      $this->io()->success(sprintf('%d job(s) processed cleanly.', $processed));
    }
    if ($remaining > 0) {
      $this->io()->writeln(sprintf('%d item(s) still pending.', $remaining));
    }

    // Non-zero on failure so CI and cron wrappers can notice.
    return $failed > 0 ? 1 : 0;
  }

  /**
   * One-line summary of what an applied job wrote.
   */
  private function summariseCounts(ImportJob $job): string {
    $counts = $job->report['counts'] ?? NULL;
    if (!is_array($counts) || $counts === []) {
      return $job->progressTotal > 0 ? $job->progressCurrent . '/' . $job->progressTotal : '—';
    }
    $parts = [];
    foreach ($counts as $key => $value) {
      if (is_scalar($value) && (int) $value !== 0) {
        $parts[] = $key . '=' . $value;
      }
    }
    return $parts === [] ? '0' : implode(' ', $parts);
  }

  /**
   * The most useful string the report carries about a failure.
   */
  private function reportDetail(ImportJob $job): string {
    foreach (['abort_reason', 'error', 'message'] as $key) {
      if (isset($job->report[$key]) && is_string($job->report[$key]) && $job->report[$key] !== '') {
        return $job->report[$key];
      }
    }
    return '';
  }

  /**
   * Shortens a string for table display.
   */
  private function truncate(string $value, int $length): string {
    return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length - 1) . '…';
  }

}
