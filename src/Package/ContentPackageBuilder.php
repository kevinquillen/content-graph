<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\content_graph\ContentGraphProviderManagerInterface;
use Drupal\content_graph\GraphTraversalInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;

/**
 * Default orchestrator for promotion package creation.
 *
 * The build flow is:
 *
 *   roots
 *     -> GraphTraversal::dependencyClosure
 *     -> load each entity by UUID
 *     -> route each entity through its provider's serializeForPackage()
 *     -> AssetCollector for file entities
 *     -> StructuralDependencyCollector for the requires block
 *     -> PackageManifestBuilder
 *     -> PackageWriter
 *
 * Entities the closure flagged as deleted, or whose provider returned an
 * empty payload (config entities, opt-out providers), are skipped and
 * reported in the build report so the operator can audit omissions.
 */
final readonly class ContentPackageBuilder implements ContentPackageBuilderInterface {

  public function __construct(
    private GraphTraversalInterface $traversal,
    private ContentGraphProviderManagerInterface $providerManager,
    private StructuralDependencyCollectorInterface $structuralCollector,
    private AssetCollectorInterface $assetCollector,
    private PackageManifestBuilderInterface $manifestBuilder,
    private PackageWriterInterface $writer,
    private EntityTypeManagerInterface $entityTypeManager,
    private ConfigFactoryInterface $configFactory,
    private TimeInterface $time,
    private UuidInterface $uuidGenerator,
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
  ): array {
    $assembled = $this->assemble($roots, $operatorUuid, $options);

    // Adapter while the streaming pipeline is wired in. Phase 2a streaming
    // refactor lifts the entity loop out of assemble() so payloads no longer
    // need to be buffered in $assembled['payloads']. Until then, replay the
    // buffered payloads through the streaming writer one at a time.
    $this->writer->open($outputPath);
    try {
      $this->writer->writeGraph($assembled['graph']);
      foreach ($assembled['payloads'] as $packagePath => $payload) {
        $this->writer->writeEntity($packagePath, $payload);
      }
      foreach ($assembled['assets'] as $asset) {
        $this->writer->writeAsset($asset);
      }
      $this->writer->writeManifest($assembled['manifest']);
      $this->writer->close();
    } catch (\Throwable $e) {
      $this->writer->abort();
      throw $e;
    }

    return $assembled['report'] + ['output_path' => $outputPath];
  }

  /**
   * {@inheritdoc}
   */
  public function preview(
    array $roots,
    ?string $operatorUuid = NULL,
    array $options = [],
  ): array {
    $assembled = $this->assemble($roots, $operatorUuid, $options);
    return [
      'manifest' => $assembled['manifest'],
      'report' => $assembled['report'],
    ];
  }

  /**
   * Runs the full assembly pipeline without writing the zip.
   *
   * @return array{
   *   manifest: array,
   *   graph: array,
   *   payloads: array<string, array>,
   *   assets: list<Asset>,
   *   report: array{
   *     package_uuid: string,
   *     counts: array{entities: int, edges: int, assets: int},
   *     warnings: list<string>,
   *     skipped: list<array{entity_type: string, uuid: string, reason: string}>,
   *   },
   * }
   */
  private function assemble(array $roots, ?string $operatorUuid, array $options): array {
    $packageUuid = $this->uuidGenerator->generate();
    $includePrivate = (bool) ($options['include_private'] ?? FALSE);
    $sourceBaseUrl = $options['source_base_url'] ?? NULL;
    $warnings = [];
    $skipped = [];

    $closure = $this->traversal->dependencyClosure($roots);

    [$payloads, $entitiesForRequires, $fileEntities, $entitySkips, $entityWarnings] = $this->serializeClosureEntities($closure['entities']);
    $skipped = array_merge($skipped, $entitySkips);
    $warnings = array_merge($warnings, $entityWarnings);

    $assetResult = $this->assetCollector->collect($fileEntities, $includePrivate);
    $warnings = array_merge($warnings, $assetResult['warnings']);

    $requires = $this->structuralCollector->collect($entitiesForRequires);

    foreach ($closure['missing'] as $missing) {
      $warnings[] = sprintf(
        'Closure references missing entity %s:%s',
        $missing['target_entity_type'],
        (string) ($missing['target_uuid'] ?? $missing['target_id'] ?? 'unknown'),
      );
    }
    foreach ($closure['cycles'] as $cycle) {
      $warnings[] = 'Dependency cycle detected: ' . implode(' -> ', $cycle['path']);
    }

    $manifest = $this->manifestBuilder->build(
      packageUuid: $packageUuid,
      roots: $roots,
      requires: $requires,
      entityCount: count($payloads),
      edgeCount: count($closure['edges']),
      assetCount: count($assetResult['assets']),
      createdTimestamp: $this->time->getRequestTime(),
      createdByUuid: $operatorUuid,
      sourceSiteUuid: (string) $this->configFactory->get('system.site')->get('uuid'),
      sourceBaseUrl: $sourceBaseUrl,
      warnings: $warnings,
    );

    $graph = [
      'schema' => 'drupal-content-graph-package-graph/v1',
      'roots' => array_values($roots),
      'entities' => $closure['entities'],
      'edges' => $closure['edges'],
      'missing' => $closure['missing'],
      'cycles' => $closure['cycles'],
    ];

    return [
      'manifest' => $manifest,
      'graph' => $graph,
      'payloads' => $payloads,
      'assets' => $assetResult['assets'],
      'report' => [
        'package_uuid' => $packageUuid,
        'counts' => [
          'entities' => count($payloads),
          'edges' => count($closure['edges']),
          'assets' => count($assetResult['assets']),
        ],
        'warnings' => $warnings,
        'skipped' => $skipped,
      ],
    ];
  }

  /**
   * Loads each closure entity, runs its provider, and collects payloads.
   *
   * @return array{
   *   0: array<string, array>,
   *   1: list<ContentEntityInterface>,
   *   2: list<FileInterface>,
   *   3: list<array{entity_type: string, uuid: string, reason: string}>,
   *   4: list<string>,
   * }
   *   [payloads keyed by package path, entities for requires collector,
   *   file entities for asset collector, skip records, warnings]
   */
  private function serializeClosureEntities(array $closureEntities): array {
    $payloads = [];
    $entitiesForRequires = [];
    $files = [];
    $skipped = [];
    $warnings = [];

    foreach ($closureEntities as $row) {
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

      $payloads[$this->packagePath($entityType, $uuid)] = $payload;
      if ($entity instanceof ContentEntityInterface) {
        $entitiesForRequires[] = $entity;
      }
      if ($entity instanceof FileInterface) {
        $files[] = $entity;
      }

      if (!empty($payload['warnings'])) {
        foreach ($payload['warnings'] as $warning) {
          $warnings[] = sprintf('[%s:%s] %s', $entityType, $uuid, $warning);
        }
      }
    }

    ksort($payloads);
    return [$payloads, $entitiesForRequires, $files, $skipped, $warnings];
  }

  /**
   * Loads an entity by UUID, returning NULL when not present.
   */
  private function loadEntityByUuid(string $entityType, string $uuid): ?EntityInterface {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($entityType);
    $entities = $storage->loadByProperties(['uuid' => $uuid]);
    $entity = reset($entities);
    return $entity instanceof EntityInterface ? $entity : NULL;
  }

  /**
   * Package-relative path for one entity payload.
   */
  private function packagePath(string $entityType, string $uuid): string {
    return sprintf('entities/%s/%s.json', $entityType, $uuid);
  }

}
