<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Default import planner: package -> validator -> preflight -> per-entity plan.
 *
 * Flow:
 *
 *   open package
 *   -> validate (refuse early if the package itself is bad)
 *   -> structural preflight against target
 *   -> for each packaged entity:
 *        match against target by UUID
 *        compare packaged content_hash vs target content_hash
 *        emit PlanItem with status
 *   -> include missing-dependency findings from graph.json
 *   -> close package
 *
 * Target hashes are read from the content_graph_entity projection
 * (cheap) rather than normalized live (expensive). The projection is
 * kept current by the indexer / live indexer; a stale projection is
 * an operational bug, not a planner concern.
 *
 * Conflict detection: when the target's current content_hash differs
 * from both the package's hash and the hash this entity was last
 * imported at, the target has been edited independently since the last
 * import. That emits `conflict` instead of `create_revision` so the
 * operator must decide whether to overwrite. When no import log exists
 * for the entity, hash mismatch always plans as `create_revision`
 * (first-time imports cannot detect divergence).
 */
final readonly class ImportPlanner implements ImportPlannerInterface {

  public function __construct(
    private PackageReaderInterface $reader,
    private PackageValidatorInterface $validator,
    private StructuralPreflightInterface $preflight,
    private EntityMatcherInterface $matcher,
    private EntityTypeManagerInterface $entityTypeManager,
    private GraphDatabaseInterface $graphDatabase,
    private ImportLogInterface $importLog,
    private ?ContentPreflightInterface $contentPreflight = NULL,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function plan(string $packagePath): ImportPlan {
    $this->reader->open($packagePath);
    try {
      $validation = $this->validator->validate($this->reader);

      if (!$validation['valid']) {
        // Bad package: skip everything else; the operator must fix the
        // package before the planner has anything useful to say.
        return new ImportPlan(
          packageUuid: $this->safePackageUuid(),
          items: [],
          preflight: ['passed' => FALSE, 'findings' => []],
          validation: $validation,
        );
      }

      $manifest = $this->reader->getManifest();
      $graph = $this->reader->getGraph();
      $preflight = $this->preflight->check($manifest['requires'] ?? []);

      // Content-level preflight: each submodule contributes its own
      // walker (Site Studio's componentId check, Canvas's component
      // version drift check, etc.). Findings merge into the same
      // preflight result; any `error`-severity finding flips passed
      // to FALSE.
      if ($this->contentPreflight !== NULL) {
        $contentFindings = $this->contentPreflight->check($this->reader);
        if ($contentFindings !== []) {
          $preflight['findings'] = array_merge($preflight['findings'] ?? [], $contentFindings);
          $preflight['passed'] = ($preflight['passed'] ?? TRUE)
            && ContentPreflightAggregator::findingsPassed($contentFindings);
        }
      }

      $packagedHashes = $this->indexPackagedHashes($graph);
      $bundlesByKey = $this->indexBundles($graph);
      $items = [];

      foreach ($this->reader->iterateEntities() as $entry) {
        $payload = $entry['payload'];
        $items[] = $this->planEntity($payload, $packagedHashes, $bundlesByKey);
      }

      foreach ($this->planMissingDependencies($graph, $packagedHashes) as $item) {
        $items[] = $item;
      }

      usort($items, static fn (ImportPlanItem $a, ImportPlanItem $b): int =>
        [$a->entityType, $a->uuid] <=> [$b->entityType, $b->uuid]);

      return new ImportPlan(
        packageUuid: (string) ($manifest['package_uuid'] ?? ''),
        items: $items,
        preflight: $preflight,
        validation: $validation,
      );
    } finally {
      $this->reader->close();
    }
  }

  /**
   * Decides the status of one packaged entity.
   *
   * @param array<string, mixed> $payload
   *   The packaged entity payload.
   * @param array<string, string> $packagedHashes
   *   Map of entity_type:uuid to content hash for packaged entities.
   * @param array<string, string> $bundlesByKey
   *   Map of entity_type:uuid to bundle for packaged entities.
   */
  private function planEntity(array $payload, array $packagedHashes, array $bundlesByKey): ImportPlanItem {
    $entityType = (string) ($payload['entity_type'] ?? '');
    $uuid = (string) ($payload['uuid'] ?? '');
    $bundle = isset($payload['bundle']) ? (string) $payload['bundle'] : NULL;
    $key = $entityType . ':' . $uuid;
    $packagedHash = $packagedHashes[$key] ?? NULL;

    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return new ImportPlanItem(
        entityType: $entityType,
        uuid: $uuid,
        bundle: $bundle,
        status: PlanItemStatus::UnsupportedEntityType,
        packagedHash: $packagedHash,
        reason: sprintf('Entity type "%s" is not defined on the target.', $entityType),
      );
    }

    $target = $this->matcher->match($entityType, $uuid, $payload);
    if ($target === NULL) {
      return new ImportPlanItem(
        entityType: $entityType,
        uuid: $uuid,
        bundle: $bundle,
        status: PlanItemStatus::Create,
        packagedHash: $packagedHash,
      );
    }

    $targetHash = $this->lookupTargetHash($entityType, $uuid);
    if ($packagedHash !== NULL && $targetHash !== NULL && hash_equals($packagedHash, $targetHash)) {
      return new ImportPlanItem(
        entityType: $entityType,
        uuid: $uuid,
        bundle: $bundle,
        status: PlanItemStatus::SkipIdentical,
        packagedHash: $packagedHash,
        targetHash: $targetHash,
      );
    }

    // Conflict detection: target diverged from the last imported state.
    $lastImported = $this->importLog->getLastImportedHash($entityType, $uuid);
    if (
      $lastImported !== NULL
      && $targetHash !== NULL
      && !hash_equals($lastImported, $targetHash)
    ) {
      return new ImportPlanItem(
        entityType: $entityType,
        uuid: $uuid,
        bundle: $bundle,
        status: PlanItemStatus::Conflict,
        packagedHash: $packagedHash,
        targetHash: $targetHash,
        reason: 'Target has been edited since the last import. Apply would discard local changes.',
        detail: ['last_imported_hash' => $lastImported],
      );
    }

    return new ImportPlanItem(
      entityType: $entityType,
      uuid: $uuid,
      bundle: $bundle,
      status: PlanItemStatus::CreateRevision,
      packagedHash: $packagedHash,
      targetHash: $targetHash,
      reason: 'Target content_hash differs from package; new revision will be cut on apply.',
    );
  }

  /**
   * Produces plan items for closure-missing dependencies.
   *
   * Covers dependencies that the target also lacks.
   *
   * @param array<string, mixed> $graph
   *   The decoded graph.json contents.
   * @param array<string, string> $packagedHashes
   *   Map of entity_type:uuid to content hash for packaged entities.
   *
   * @return list<ImportPlanItem>
   *   Plan items flagged as missing dependencies.
   */
  private function planMissingDependencies(array $graph, array $packagedHashes): array {
    $items = [];
    foreach ($graph['missing'] ?? [] as $missing) {
      $entityType = (string) ($missing['target_entity_type'] ?? '');
      $uuid = (string) ($missing['target_uuid'] ?? '');
      if ($entityType === '' || $uuid === '') {
        continue;
      }
      // Already in the package? Then the per-entity planner handled it.
      if (isset($packagedHashes[$entityType . ':' . $uuid])) {
        continue;
      }
      // Is it on the target? If so, the reference resolves at apply time
      // without operator intervention.
      if ($this->matcher->match($entityType, $uuid) !== NULL) {
        continue;
      }
      $items[] = new ImportPlanItem(
        entityType: $entityType,
        uuid: $uuid,
        bundle: NULL,
        status: PlanItemStatus::MissingDependency,
        reason: 'Referenced by the closure but absent from both package and target.',
      );
    }
    return $items;
  }

  /**
   * Builds a {entity_type}:{uuid} => content_hash map from graph.json.
   *
   * @return array<string, string>
   *   Map of entity_type:uuid to packaged content hash.
   */
  private function indexPackagedHashes(array $graph): array {
    $map = [];
    foreach ($graph['entities'] ?? [] as $row) {
      if (!isset($row['entity_type'], $row['uuid'], $row['content_hash'])) {
        continue;
      }
      $map[$row['entity_type'] . ':' . $row['uuid']] = (string) $row['content_hash'];
    }
    return $map;
  }

  /**
   * Builds a {entity_type}:{uuid} => bundle map from graph.json.
   *
   * @return array<string, string>
   *   Map of entity_type:uuid to packaged bundle.
   */
  private function indexBundles(array $graph): array {
    $map = [];
    foreach ($graph['entities'] ?? [] as $row) {
      if (!isset($row['entity_type'], $row['uuid'], $row['bundle'])) {
        continue;
      }
      $map[$row['entity_type'] . ':' . $row['uuid']] = (string) $row['bundle'];
    }
    return $map;
  }

  /**
   * Reads the target's content_hash from the local graph projection.
   */
  private function lookupTargetHash(string $entityType, string $uuid): ?string {
    $rows = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = reset($rows);
    if ($row === FALSE) {
      return NULL;
    }
    return isset($row['content_hash']) ? (string) $row['content_hash'] : NULL;
  }

  /**
   * Best-effort manifest UUID for the early-return validation-failed plan.
   */
  private function safePackageUuid(): string {
    try {
      $manifest = $this->reader->getManifest();
      return (string) ($manifest['package_uuid'] ?? '');
    }
    catch (\Throwable) {
      return '';
    }
  }

}
