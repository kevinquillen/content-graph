<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\content_graph\TrashBridge;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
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
    private TrashBridge $trash,
    private PayloadDifferInterface $differ,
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

      $items = $this->promoteStaleReferrers($items, $graph);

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
      $collision = $this->idCollision($entityType, $uuid, $payload);
      if ($collision !== NULL) {
        return new ImportPlanItem(
          entityType: $entityType,
          uuid: $uuid,
          bundle: $bundle,
          status: PlanItemStatus::IdCollision,
          packagedHash: $packagedHash,
          reason: sprintf(
            'ID %s is already used on this site by a different %s%s (uuid %s). Applying would fail on insert.',
            $collision['id'],
            $entityType,
            $collision['target_label'] !== NULL ? sprintf(', "%s"', $collision['target_label']) : '',
            $collision['target_uuid'],
          ),
          detail: $collision,
        );
      }
      // A deletion for content this target has never had. Creating it so
      // it can sit in the bin is worse than doing nothing: the target ends
      // up with an entity it never had, holding a local ID, that an editor
      // can restore into existence here.
      $deletedAt = $this->trash->packagedDeletionTime($payload);
      if ($deletedAt !== NULL) {
        return new ImportPlanItem(
          entityType: $entityType,
          uuid: $uuid,
          bundle: $bundle,
          status: PlanItemStatus::SkipAbsentDeletion,
          packagedHash: $packagedHash,
          reason: sprintf(
            'Deleted at the source and never present on this target, so there is nothing to delete. No %s with uuid %s exists here.',
            $entityType,
            $uuid,
          ),
        );
      }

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
        detail: [
          'last_imported_hash' => $lastImported,
          // What diverged, not just that something did. Without it,
          // resolving a conflict means opening two revisions and comparing
          // them by eye, which is what makes the block read as rigid
          // rather than informative.
          'diff' => $this->conflictDiff($payload, $target),
        ],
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

  /**
   * Phrases why a dependency could not be resolved.
   *
   * @param array<string, mixed> $missing
   *   The traversal's missing entry.
   * @param bool $required
   *   Whether the edge that reached it came from a required field.
   *
   * @return string
   *   An operator-facing explanation.
   */
  private function missingReason(array $missing, bool $required): string {
    $severity = $required
      ? 'Required dependency cannot be resolved'
      : 'Optional reference cannot be resolved, and is not blocking';

    return match ((string) ($missing['reason'] ?? 'missing')) {
      'deleted' => sprintf(
        '%s: deleted at the source and not present on the target.',
        $severity,
      ),
      'missing_revision' => sprintf(
        '%s: the exact revision it pins is absent from both package and target.',
        $severity,
      ),
      'unresolved_uuid' => sprintf(
        '%s: the reference names no uuid, so it cannot be matched on the target.',
        $severity,
      ),
      default => sprintf('%s: absent from both package and target.', $severity),
    };
  }

  /**
   * Detects an entity ID already occupied on the target by something else.
   *
   * Only meaningful on the create path. If the matcher found the entity by
   * uuid then the ID belongs to it already, and a revision is written
   * rather than an insert.
   *
   * The packaged payload carries the source entity's ID, because the
   * serializer emits every field definition and the ID is one of them, and
   * the applier copies it. That is deliberate: config referencing an
   * entity by ID, Views filters especially, breaks the moment two
   * environments allocate IDs independently, so preserving the source ID
   * is what keeps environments aligned.
   *
   * The cost is that an ID taken on the target by unrelated content used
   * to surface as a database integrity error partway through the apply,
   * naming a constraint rather than the content. Detecting it here puts it
   * in the plan alongside every other problem, before anything is written.
   *
   * @param string $entityType
   *   The entity type being planned.
   * @param string $uuid
   *   The packaged entity's uuid.
   * @param array<string, mixed> $payload
   *   The serialized payload, whose fields carry the source ID.
   *
   * @return array{id: string, target_uuid: string}|null
   *   The colliding ID and the uuid already holding it, or NULL when the
   *   payload names no ID or the ID is free.
   */
  private function idCollision(string $entityType, string $uuid, array $payload): ?array {
    $definition = $this->entityTypeManager->getDefinition($entityType);
    $idKey = $definition->getKey('id');
    if (!is_string($idKey) || $idKey === '') {
      return NULL;
    }
    $id = $payload['fields'][$idKey]['values'][0]['value'] ?? NULL;
    if ($id === NULL || $id === '') {
      return NULL;
    }

    $existing = $this->entityTypeManager->getStorage($entityType)->load($id);
    if ($existing === NULL) {
      return NULL;
    }
    // Same uuid means the matcher simply could not see it, which is a
    // different problem and not this one to report.
    if ((string) $existing->uuid() === $uuid) {
      return NULL;
    }
    // The label, not just the uuid. Resolving which entity is squatting
    // an ID is the whole job of clearing this block, and a bare uuid
    // means the operator's next step is a database query.
    $label = trim((string) $existing->label());
    return [
      'id' => (string) $id,
      'target_uuid' => (string) $existing->uuid(),
      'target_label' => $label !== '' ? $label : NULL,
      'target_bundle' => $existing instanceof ContentEntityInterface ? $existing->bundle() : NULL,
    ];
  }

  /**
   * Builds plan items for dependencies the package does not carry.
   *
   * @param array<string, mixed> $graph
   *   The package's graph manifest.
   * @param array<string, string> $packagedHashes
   *   Content hashes keyed by "entity_type:uuid".
   *
   * @return list<\Drupal\content_graph\Import\ImportPlanItem>
   *   One blocking item per unresolvable dependency.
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
      // An optional reference to something absent everywhere is already
      // dangling on the source, and Drupal tolerates that: a formatter
      // skips an unresolvable target silently. Blocking it would mean
      // content pointing at something purged long ago could never be
      // promoted until someone edited the dead reference out. A required
      // field still blocks, because there the reference is part of the
      // content's contract rather than incidental to it.
      $required = (bool) ($missing['required'] ?? TRUE);

      $items[] = new ImportPlanItem(
        entityType: $entityType,
        uuid: $uuid,
        bundle: NULL,
        status: $required
          ? PlanItemStatus::MissingDependency
          : PlanItemStatus::MissingOptionalDependency,
        // The traversal already distinguishes "deleted at the source"
        // from "never seen", and that distinction was being computed and
        // then discarded. It is the difference between an operator
        // looking for a missing package and one looking at an intentional
        // deletion, so it belongs in the message.
        reason: $this->missingReason($missing, $required),
        detail: ['reason' => (string) ($missing['reason'] ?? 'missing')],
      );
    }
    return $items;
  }

  /**
   * Field types whose stored reference pins a specific target revision.
   *
   * These fields do not merely name the entity they point at, they record
   * which revision of it to render. `entity_reference_revisions` keeps a
   * `target_revision_id`, and Layout Builder keeps a `block_revision_id`
   * inside each component's configuration, which
   * `InlineBlock::getEntity()` resolves with loadRevision().
   *
   * Plain `entity_reference` is deliberately absent: it stores only a
   * target_id and always renders whatever the default revision happens to
   * be, so it never goes stale.
   */
  private const REVISION_PINNING_FIELD_TYPES = [
    'entity_reference_revisions',
    'cohesion_entity_reference_revisions',
    'layout_section',
  ];

  /**
   * Promotes entities whose pinned reference would otherwise go stale.
   *
   * The applier cuts a new revision for every entity it updates. An entity
   * that pins a revision of that child therefore has to be rewritten too,
   * or it keeps pointing at the revision the target held beforehand and
   * renders the old content. Nothing about the referrer's own hash changes
   * when only its child changed, so without this it plans as
   * skip_identical and is never written.
   *
   * Confirmed behavior rather than theory: updating a child paragraph with
   * setNewRevision(TRUE) and leaving its parent alone moves the child's
   * default revision while the parent's target_revision_id stays put, and
   * entity_reference_revisions renders the pinned revision.
   *
   * Runs to a fixpoint. Promoting a parent means that parent will itself
   * receive a new revision on the target, which staleness its own
   * referrers in turn, so one pass up the tree is not enough. Only
   * revision-pinning edges propagate, which keeps the walk inside
   * paragraph and layout trees instead of spreading across every
   * reference in the graph.
   *
   * @param list<\Drupal\content_graph\Import\ImportPlanItem> $items
   *   The planned items.
   * @param array<string, mixed> $graph
   *   The decoded graph.json contents supplying the edges.
   *
   * @return list<\Drupal\content_graph\Import\ImportPlanItem>
   *   The items, with stale referrers promoted to create_revision.
   */
  private function promoteStaleReferrers(array $items, array $graph): array {
    $byKey = [];
    foreach ($items as $index => $item) {
      $byKey[$item->entityType . ':' . $item->uuid] = $index;
    }

    // referrers[targetKey] = [sourceKey, ...] across revision-pinning
    // edges only.
    $referrers = [];
    foreach ($graph['edges'] ?? [] as $edge) {
      if (!in_array((string) ($edge['field_type'] ?? ''), self::REVISION_PINNING_FIELD_TYPES, TRUE)) {
        continue;
      }
      $sourceKey = (string) ($edge['source_entity_type'] ?? '') . ':' . (string) ($edge['source_uuid'] ?? '');
      $targetKey = (string) ($edge['target_entity_type'] ?? '') . ':' . (string) ($edge['target_uuid'] ?? '');
      if ($sourceKey === $targetKey || !isset($byKey[$sourceKey], $byKey[$targetKey])) {
        continue;
      }
      $referrers[$targetKey][] = $sourceKey;
    }
    if ($referrers === []) {
      return $items;
    }

    // Seed with everything the applier will actually write, then walk
    // backwards. `visited` doubles as the cycle guard; this graph really
    // does contain cycles.
    $queue = [];
    $visited = [];
    foreach ($items as $item) {
      if ($item->status === PlanItemStatus::Create || $item->status === PlanItemStatus::CreateRevision) {
        $key = $item->entityType . ':' . $item->uuid;
        $queue[] = $key;
        $visited[$key] = TRUE;
      }
    }

    $promoted = [];
    while ($queue !== []) {
      $key = array_shift($queue);
      foreach ($referrers[$key] ?? [] as $sourceKey) {
        if (isset($visited[$sourceKey])) {
          continue;
        }
        $visited[$sourceKey] = TRUE;
        $index = $byKey[$sourceKey];
        // Only skip_identical is promotable. Blocking statuses keep their
        // meaning so a conflict still stops the apply, and Create /
        // CreateRevision are already being written.
        if ($items[$index]->status !== PlanItemStatus::SkipIdentical) {
          continue;
        }
        $promoted[$index] = TRUE;
        $queue[] = $sourceKey;
      }
    }

    foreach (array_keys($promoted) as $index) {
      $existing = $items[$index];
      $items[$index] = new ImportPlanItem(
        entityType: $existing->entityType,
        uuid: $existing->uuid,
        bundle: $existing->bundle,
        status: PlanItemStatus::CreateRevision,
        packagedHash: $existing->packagedHash,
        targetHash: $existing->targetHash,
        reason: 'Pins a revision of an entity this import rewrites; rewritten so the reference does not point at the superseded revision.',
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
   * The field-level differences behind one conflict.
   *
   * Computed only for conflicts. Every other status either has no target to
   * compare against or is not a disagreement, and serializing the target
   * costs a full field walk per entity — worth paying for the handful of
   * items an operator has to make a decision about, not for a package of
   * five hundred that all apply cleanly.
   *
   * Never fatal. A diff is an explanation of a conflict, and failing to
   * produce one must not turn a legible blocking status into an exception
   * that hides it.
   *
   * @param array<string, mixed> $payload
   *   The packaged entity payload.
   * @param \Drupal\Core\Entity\EntityInterface $target
   *   The entity this site holds under the same uuid.
   *
   * @return list<array<string, mixed>>
   *   The differences, in array form for storage alongside the plan.
   */
  private function conflictDiff(array $payload, EntityInterface $target): array {
    if (!$target instanceof ContentEntityInterface) {
      return [];
    }

    try {
      return array_map(
        static fn (PayloadDiff $difference): array => $difference->toArray(),
        $this->differ->diff($payload, $target),
      );
    }
    catch (\Throwable) {
      return [];
    }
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
