<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Integrity;

use Drupal\content_graph_canvas_migration\Convert\InstanceConversionResult;
use Drupal\content_graph_canvas_migration\Convert\TreeConverter;
use Drupal\content_graph_canvas_migration\Convert\TreeConversionResult;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\migrate\Plugin\MigrationPluginManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Default integrity verifier — re-walks source, compares to target,
 * emits per-page IntegrityScore.
 *
 * Acknowledgements are reconciled in `collectDrops()` via a single
 * batch lookup against the `AcknowledgementRepository`. Drops
 * whose signatures match a persisted acknowledgement are returned
 * with `acknowledged = TRUE`, which lifts the page's score status
 * from DROPS_PRESENT to ACKNOWLEDGED when every drop is signed off.
 */
final readonly class IntegrityVerifier implements IntegrityVerifierInterface {

  /**
   * Migration id whose map table this verifier consults.
   *
   * Hardcoded for v1 because the submodule ships exactly one
   * migration. Future multi-builder support generalizes this
   * (e.g. one verifier per source builder, registered by
   * `source_builder` discriminator).
   */
  private const string MIGRATION_ID = 'cohesion_to_canvas';

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private MigrationPluginManagerInterface $migrationManager,
    private TreeConverter $treeConverter,
    private AcknowledgementRepositoryInterface $acknowledgements,
    private LoggerInterface $logger,
  ) {
  }

  public function verify(string $sourceUuid): IntegrityScore {
    try {
      $source = $this->loadByUuid('cohesion_layout', $sourceUuid);
    }
    catch (\Throwable $e) {
      return IntegrityScore::fail($sourceUuid, NULL, 'source_load_error: ' . $e->getMessage());
    }
    if ($source === NULL) {
      return IntegrityScore::fail($sourceUuid, NULL, 'source_not_found');
    }

    $targetEntityId = $this->lookupTargetId((int) $source->id());
    if ($targetEntityId === NULL) {
      return IntegrityScore::notMigrated($sourceUuid);
    }
    $target = $this->entityTypeManager->getStorage('canvas_page')->load($targetEntityId);
    if (!$target instanceof ContentEntityInterface) {
      return IntegrityScore::fail($sourceUuid, NULL, 'target_load_failed');
    }
    $targetUuid = (string) $target->uuid();

    $jsonValues = (string) ($source->get('json_values')->value ?? '');
    if ($jsonValues === '') {
      // Empty source produces empty target by definition. CLEAN.
      return IntegrityScore::clean($sourceUuid, $targetUuid);
    }
    $decoded = json_decode($jsonValues, TRUE);
    if (!is_array($decoded)) {
      return IntegrityScore::fail($sourceUuid, $targetUuid, 'source_json_invalid');
    }
    $canvas = is_array($decoded['canvas'] ?? NULL) ? $decoded['canvas'] : [];
    $model = is_array($decoded['model'] ?? NULL) ? $decoded['model'] : [];

    try {
      $result = $this->treeConverter->convert($canvas, $model);
    }
    catch (\Throwable $e) {
      $this->logger->error('IntegrityVerifier re-walk threw for cohesion_layout %uuid: %msg', [
        '%uuid' => $sourceUuid,
        '%msg' => $e->getMessage(),
      ]);
      return IntegrityScore::fail($sourceUuid, $targetUuid, 'rewalk_exception: ' . $e->getMessage());
    }

    $expectedItemCount = count($result->items);
    $actualItemCount = $target->get('components')->count();
    if ($expectedItemCount !== $actualItemCount) {
      // Structural drift: target was edited post-migration, or the
      // migration applied partially. Operator must re-run.
      return IntegrityScore::fail(
        $sourceUuid,
        $targetUuid,
        sprintf('tree_count_mismatch: expected %d items, target has %d', $expectedItemCount, $actualItemCount),
      );
    }

    $drops = $this->collectDrops($result, $canvas, $model);
    return IntegrityScore::withDrops($sourceUuid, $targetUuid, $drops);
  }

  public function verifyMany(array $sourceUuids): array {
    $scores = [];
    foreach ($sourceUuids as $uuid) {
      $scores[] = $this->verify($uuid);
    }
    return $scores;
  }

  /**
   * Translates a TreeConversionResult's audit dimensions into
   * DropRecord objects with stable signatures.
   *
   * @return list<DropRecord>
   */
  private function collectDrops(TreeConversionResult $result, array $canvas, array $model): array {
    $drops = [];

    foreach ($result->unmappedInstances as $unmapped) {
      $isDescendant = ($unmapped['reason'] ?? '') === 'descendant_of_unmapped';
      $kind = $isDescendant ? DropRecord::KIND_DESCENDANT_OF_UNMAPPED : DropRecord::KIND_UNMAPPED_INSTANCE;
      $componentId = (string) ($unmapped['component_id'] ?? '');
      $uuid = (string) ($unmapped['uuid'] ?? '');
      $signature = $isDescendant
        ? DropRecord::signatureForDescendantOfUnmapped($componentId)
        : DropRecord::signatureForUnmappedInstance($componentId);
      $drops[] = new DropRecord(
        kind: $kind,
        identifier: $uuid !== '' ? "instance:$uuid" : "component:$componentId",
        reason: (string) ($unmapped['reason'] ?? 'no_mapping'),
        signature: $signature,
      );
    }

    // Per-instance dropped fields. Need each instance's source
    // componentId to build the signature; we read it from the
    // canvas tree by uuid since the InstanceConversionResult
    // doesn't carry it back.
    $componentIdByInstance = $this->indexInstanceComponentIds($canvas);
    foreach ($result->instanceResults as $idx => $instanceResult) {
      \assert($instanceResult instanceof InstanceConversionResult);
      if ($instanceResult->droppedFields === []) {
        continue;
      }
      // items[$idx] aligns with instanceResults[$idx] per the
      // TreeConverter's contract.
      $instanceUuid = $result->items[$idx]->uuid ?? '';
      $componentId = $componentIdByInstance[$instanceUuid] ?? '';
      foreach ($instanceResult->droppedFields as $fieldUuid => $reason) {
        $drops[] = new DropRecord(
          kind: DropRecord::KIND_DROPPED_FIELD,
          identifier: "field:$instanceUuid:$fieldUuid",
          reason: (string) $reason,
          signature: DropRecord::signatureForDroppedField($componentId, (string) $fieldUuid),
        );
      }
      foreach ($instanceResult->warnings as $warning) {
        $text = (string) $warning;
        $drops[] = new DropRecord(
          kind: DropRecord::KIND_TRANSLATOR_WARNING,
          identifier: "instance:$instanceUuid",
          reason: $text,
          signature: DropRecord::signatureForTranslatorWarning($text),
        );
      }
    }

    foreach ($result->warnings as $warning) {
      $text = (string) $warning;
      $drops[] = new DropRecord(
        kind: DropRecord::KIND_TREE_WARNING,
        identifier: 'tree',
        reason: $text,
        signature: DropRecord::signatureForTreeWarning($text),
      );
    }

    return $this->reconcileWithAcknowledgements($drops);
  }

  /**
   * Marks drops whose signatures match an acknowledgement.
   *
   * Batch lookup — one query per verify() call regardless of drop
   * count. Acknowledgement records survive re-runs of verify so a
   * drop class signed off once stays signed off until explicitly
   * revoked.
   *
   * @param list<DropRecord> $drops
   *
   * @return list<DropRecord>
   */
  private function reconcileWithAcknowledgements(array $drops): array {
    if ($drops === []) {
      return $drops;
    }
    $signatures = array_map(static fn (DropRecord $d): string => $d->signature, $drops);
    $ackedSet = $this->acknowledgements->acknowledgedSet($signatures);
    if ($ackedSet === []) {
      return $drops;
    }
    return array_map(
      static fn (DropRecord $d): DropRecord => isset($ackedSet[$d->signature])
        ? $d->withAcknowledgement()
        : $d,
      $drops,
    );
  }

  /**
   * Walks the canvas tree to build (instance_uuid → component_id).
   *
   * Used to resolve the source componentId for a given instance
   * when building dropped-field signatures.
   *
   * @return array<string, string>
   */
  private function indexInstanceComponentIds(array $canvas): array {
    $map = [];
    $stack = $canvas;
    while ($stack !== []) {
      $node = array_pop($stack);
      if (!is_array($node)) {
        continue;
      }
      if (isset($node['uuid'], $node['componentId']) && is_string($node['uuid']) && is_string($node['componentId'])) {
        $map[$node['uuid']] = $node['componentId'];
      }
      if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $child) {
          $stack[] = $child;
        }
      }
    }
    return $map;
  }

  /**
   * Looks up the canvas_page entity id for a cohesion_layout id
   * via the Migrate API's map table.
   *
   * Returns NULL when the source has no migration row (never
   * imported, or rolled back).
   */
  private function lookupTargetId(int $cohesionLayoutId): ?int {
    try {
      $migration = $this->migrationManager->createInstance(self::MIGRATION_ID);
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not load migration %id: %msg', [
        '%id' => self::MIGRATION_ID,
        '%msg' => $e->getMessage(),
      ]);
      return NULL;
    }
    if ($migration === NULL) {
      return NULL;
    }
    $idMap = $migration->getIdMap();
    $destIds = $idMap->lookupDestinationIds(['id' => $cohesionLayoutId]);
    if ($destIds === []) {
      return NULL;
    }
    $first = reset($destIds);
    if (!is_array($first) || $first === []) {
      return NULL;
    }
    $destId = reset($first);
    return is_numeric($destId) ? (int) $destId : NULL;
  }

  /**
   * Loads one entity by UUID.
   *
   * @return ContentEntityInterface|null
   *   The entity, or NULL when no entity of that type has the UUID.
   */
  private function loadByUuid(string $entityTypeId, string $uuid): ?ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $matches = $storage->loadByProperties(['uuid' => $uuid]);
    if ($matches === []) {
      return NULL;
    }
    $entity = reset($matches);
    return $entity instanceof ContentEntityInterface ? $entity : NULL;
  }

}
