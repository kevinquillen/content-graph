<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileSystemInterface;

/**
 * Default import applier.
 *
 * Flow:
 *
 *   plan = planner.plan(packagePath)
 *   if !plan.canApply():           abort, return reasons
 *   open reader
 *   load entity payloads into memory keyed by entity_type:uuid
 *   compute topological order from graph.json edges
 *   for each plan item in topo order:
 *       payload    = payloads[item.key]
 *       existing = matcher.match(item.entity_type, item.uuid)
 *       result     = entityApplier.apply(item, payload, existing)
 *       if success: importLog.record(item, applied_hash)
 *       else:       stop, return partial report
 *   close reader
 *   return report
 *
 * Topological order ensures references resolve first: if A references B
 * and both are in the package, B is applied first so A's reference
 * resolves cleanly. Cycles are detected and tolerated — cycle members
 * apply in arbitrary order with a warning; references that cannot
 * resolve degrade gracefully via the EntityApplier's warning path.
 *
 * Failure stops the apply but leaves successfully-applied items in
 * place. The audit log records what landed; re-running the import
 * after fixing the underlying cause will skip-identical the already-
 * applied items and continue from where the failure happened.
 */
final readonly class ImportApplier implements ImportApplierInterface {

  public function __construct(
    private ImportPlannerInterface $planner,
    private PackageReaderInterface $reader,
    private EntityMatcherInterface $matcher,
    private EntityApplierInterface $entityApplier,
    private AssetApplierInterface $assetApplier,
    private ImportLogInterface $importLog,
    private TimeInterface $time,
    private Connection $database,
    private FileSystemInterface $fileSystem,
    private GraphDatabaseInterface $graphDatabase,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function apply(
    string $packagePath,
    ?string $operatorUuid = NULL,
    ?callable $progress = NULL,
    bool $rollbackOnFailure = TRUE,
  ): ImportApplyReport {
    $plan = $this->planner->plan($packagePath);
    if (!$plan->canApply()) {
      return new ImportApplyReport(
        packageUuid: $plan->packageUuid,
        started: FALSE,
        completed: FALSE,
        items: [],
        warnings: [],
        abortReason: $this->summarizeUnappliable($plan),
        blockedItems: array_map(
          static fn (ImportPlanItem $item): array => $item->toArray(),
          array_values(array_filter(
            $plan->items,
            static fn (ImportPlanItem $item): bool => $item->status->isBlocking(),
          )),
        ),
      );
    }

    $this->reader->open($packagePath);
    try {
      $payloads = $this->loadPayloads();
      $graph = $this->reader->getGraph();
      $assetsManifest = $this->reader->getAssetsManifest();
      $orderedItems = $this->topologicalOrder($plan->items, $graph);

      $results = [];
      $warnings = [];
      $newlyWrittenAssetPaths = [];
      // Real paths holding bytes this run displaced, keyed by the target
      // uri that replaced them. Restored on rollback so an aborted import
      // does not leave a hole where a file used to be.
      $replacedAssetBackups = [];
      $total = count($orderedItems);
      $processed = 0;
      $rolledBack = FALSE;
      $abortReason = NULL;

      // Database transaction wraps every entity save and every import
      // log row. On a failure (when rollback is enabled), the
      // transaction unwinds and every DB change made by this apply run
      // disappears. Asset bytes written to disk are tracked separately
      // and removed below; pre-existing bytes hit by the dedup path are
      // left alone.
      $transaction = $rollbackOnFailure ? $this->database->startTransaction('content_graph_import') : NULL;

      try {
        foreach ($orderedItems as $item) {
          $processed++;
          $key = $item->entityType . ':' . $item->uuid;
          $payload = $payloads[$key] ?? NULL;

          // Informational rows name an entity the package does not
          // contain, so there is nothing to write and the payload check
          // below would abort the whole run on them.
          if (!$item->status->isApplicable()) {
            $this->emitProgress($progress, $processed, $total, $item);
            continue;
          }

          if ($payload === NULL && $item->status !== PlanItemStatus::SkipIdentical) {
            $results[] = new ApplyItemResult(
              entityType: $item->entityType,
              uuid: $item->uuid,
              status: $item->status,
              success: FALSE,
              errorMessage: 'Package has no payload for this plan item.',
            );
            $this->emitProgress($progress, $processed, $total, $item);
            $abortReason = 'Missing payload aborted apply.';
            break;
          }

          $existing = $item->status === PlanItemStatus::CreateRevision
            ? $this->matcher->match($item->entityType, $item->uuid)
            : NULL;

          // File entities ship bytes alongside their row. Land the bytes
          // first so the File entity's uri references existing content on
          // save.
          //
          // Failure is fatal when the package actually carries an asset
          // row for this file. It used to be a warning, on the reasoning
          // that Drupal tolerates a File row pointing at missing bytes.
          // It does, but the result was an import that reported success
          // while producing a File entity whose bytes never landed, which
          // is a broken reference presented as a completed promotion.
          //
          // When there is no asset row the failure stays a warning: the
          // package never claimed to carry those bytes, which is the
          // ordinary case for a file the target already holds.
          if ($item->entityType === 'file' && in_array($item->status, [
            PlanItemStatus::Create,
            PlanItemStatus::CreateRevision,
          ], TRUE)) {
            $assetResult = $this->assetApplier->apply($item->uuid, $assetsManifest, $this->reader);
            if (!$assetResult->success) {
              $warnings[] = sprintf('[file:%s] asset transfer failed: %s', $item->uuid, $assetResult->errorMessage ?? 'unknown');
              if ($this->packageCarriesAsset($item->uuid, $assetsManifest)) {
                $results[] = new ApplyItemResult(
                  entityType: $item->entityType,
                  uuid: $item->uuid,
                  status: $item->status,
                  success: FALSE,
                  errorMessage: sprintf(
                    'Asset transfer failed: %s',
                    $assetResult->errorMessage ?? 'unknown',
                  ),
                );
                $this->emitProgress($progress, $processed, $total, $item);
                $abortReason = sprintf(
                  'Apply aborted on file:%s — its packaged bytes could not be landed.',
                  $item->uuid,
                );
                break;
              }
            }
            elseif ($assetResult->bytesWritten && $assetResult->targetUri !== NULL) {
              $newlyWrittenAssetPaths[] = $assetResult->targetUri;
              if ($assetResult->replacedBackupPath !== NULL) {
                $replacedAssetBackups[$assetResult->targetUri] = $assetResult->replacedBackupPath;
              }
            }
            foreach ($assetResult->warnings as $w) {
              $warnings[] = sprintf('[file:%s] %s', $item->uuid, $w);
            }
          }

          $result = $this->entityApplier->apply($item, $payload ?? [], $existing);
          $applyItem = new ApplyItemResult(
            entityType: $item->entityType,
            uuid: $item->uuid,
            status: $item->status,
            success: $result->success,
            entityId: $result->entityId,
            errorMessage: $result->errorMessage,
            warnings: $result->warnings,
          );
          $results[] = $applyItem;
          foreach ($result->warnings as $warning) {
            $warnings[] = sprintf('[%s:%s] %s', $item->entityType, $item->uuid, $warning);
          }
          $this->emitProgress($progress, $processed, $total, $item);

          if (!$result->success) {
            $abortReason = sprintf(
              'Apply aborted on %s:%s — %s',
              $item->entityType,
              $item->uuid,
              $result->errorMessage ?? 'unknown error',
            );
            break;
          }

          // Record what THIS site now holds, not what the package said.
          //
          // The log exists for one question: has the target been edited
          // since we last imported it. Conflict detection answers it by
          // comparing this value against the target's current projection
          // hash, so both sides of that comparison have to be computed
          // here. Recording the packaged hash compared a source-computed
          // hash against a target-computed one, and those agree only if
          // every site derives byte-identical hashes for identical
          // content — which stops being true the moment the two sites
          // differ in installed fields, Trash's `deleted` among them.
          //
          // The symptom was every entity conflicting on its *second*
          // import, blocking the whole package, and reporting that the
          // target had been edited when nobody had touched it.
          $appliedHash = $this->localHashFor($item->entityType, $item->uuid)
            ?? $item->packagedHash;
          if ($appliedHash !== NULL) {
            $this->importLog->record(
              entityType: $item->entityType,
              uuid: $item->uuid,
              importedHash: $appliedHash,
              packageUuid: $plan->packageUuid,
              operatorUuid: $operatorUuid,
              status: $item->status->value,
              importedAt: $this->time->getRequestTime(),
            );
          }
        }

        if ($abortReason !== NULL) {
          // Failure path: roll back DB changes and remove asset bytes
          // we wrote during this run. Dedup-hit paths stay because they
          // pre-existed.
          if ($transaction !== NULL) {
            $transaction->rollBack();
            $rolledBack = TRUE;
          }
          $this->cleanupAssets($newlyWrittenAssetPaths, $replacedAssetBackups);
        }
        else {
          // Committed, so the displaced originals are no longer needed.
          $this->discardAssetBackups($replacedAssetBackups);
        }
        // Success path: $transaction goes out of scope and commits.
      }
      catch (\Throwable $e) {
        if ($transaction !== NULL) {
          $transaction->rollBack();
          $rolledBack = TRUE;
        }
        $this->cleanupAssets($newlyWrittenAssetPaths, $replacedAssetBackups);
        throw $e;
      }

      return new ImportApplyReport(
        packageUuid: $plan->packageUuid,
        started: TRUE,
        completed: $abortReason === NULL,
        items: $results,
        warnings: $warnings,
        abortReason: $abortReason,
        rolledBack: $rolledBack,
      );
    } finally {
      $this->reader->close();
    }
  }

  /**
   * Whether the package claims to carry bytes for this file.
   *
   * Distinguishes "the transfer failed" from "there was nothing to
   * transfer". Only the former is fatal: a package with no row for a file
   * never promised its bytes, which is normal for content the target
   * already holds.
   *
   * @param string $fileUuid
   *   The File entity uuid.
   * @param array|null $assetsManifest
   *   The decoded assets.json, or NULL when the package carries none.
   *
   * @return bool
   *   TRUE when a row exists for this uuid.
   */
  private function packageCarriesAsset(string $fileUuid, ?array $assetsManifest): bool {
    foreach ($assetsManifest['assets'] ?? [] as $row) {
      if (is_array($row) && ($row['file_uuid'] ?? NULL) === $fileUuid) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Undoes this run's asset writes after a rollback.
   *
   * Removing the new bytes is only half of it. Where a write replaced an
   * existing file, unlinking alone left nothing at all, which is a worse
   * state than the one the import started from, so the displaced original
   * is renamed back over the destination first.
   *
   * Everything here is best effort and silent on failure: the database
   * rollback has already happened and this is post-failure cleanup, so
   * throwing would replace a reported failure with an unreported one.
   *
   * @param list<string> $paths
   *   Target URIs the AssetApplier wrote during this run.
   * @param array<string, string> $backups
   *   Real paths of displaced originals, keyed by the target uri that
   *   replaced them.
   */
  private function cleanupAssets(array $paths, array $backups = []): void {
    foreach ($paths as $path) {
      // The filesystem service, not PHP's realpath(), which knows nothing
      // about public:// or private://. The previous code claimed to
      // resolve through Drupal and did not.
      $real = $this->fileSystem->realpath($path);
      $target = ($real !== FALSE && $real !== NULL) ? $real : $path;

      $backup = $backups[$path] ?? NULL;
      if ($backup !== NULL && is_file($backup)) {
        // Restore, which also replaces the new bytes in one step.
        if (@rename($backup, $target)) {
          continue;
        }
      }
      if (is_file($target)) {
        @unlink($target);
      }
    }
    // Anything left, for instance a backup whose target was never written,
    // is dropped so the directory is not littered.
    $this->discardAssetBackups(array_diff_key($backups, array_flip($paths)));
  }

  /**
   * Drops displaced originals once the import has committed.
   *
   * @param array<string, string> $backups
   *   Real paths of displaced originals, keyed by target uri.
   */
  private function discardAssetBackups(array $backups): void {
    foreach ($backups as $backup) {
      if (is_file($backup)) {
        @unlink($backup);
      }
    }
  }

  /**
   * Loads every entity payload into memory keyed by entity_type:uuid.
   *
   * @return array<string, array>
   *   Entity payloads keyed by entity_type:uuid.
   */
  private function loadPayloads(): array {
    $payloads = [];
    foreach ($this->reader->iterateEntities() as $entry) {
      $p = $entry['payload'];
      $key = (string) ($p['entity_type'] ?? '') . ':' . (string) ($p['uuid'] ?? '');
      $payloads[$key] = $p;
    }
    return $payloads;
  }

  /**
   * Sorts plan items so prerequisites apply before dependents.
   *
   * Implements Kahn's algorithm against the dependency graph derived
   * from graph.json edges. Cycle members fall through to "arbitrary
   * append" after Kahn's drains; that path also produces a warning
   * indirectly via the EntityApplier when references cannot resolve.
   *
   * @param list<ImportPlanItem> $items
   *   The plan items to order.
   * @param array<string, mixed> $graph
   *   The decoded graph.json contents supplying dependency edges.
   *
   * @return list<ImportPlanItem>
   *   The plan items ordered so prerequisites precede dependents.
   */
  private function topologicalOrder(array $items, array $graph): array {
    $byKey = [];
    foreach ($items as $item) {
      $byKey[$item->entityType . ':' . $item->uuid] = $item;
    }
    if ($byKey === []) {
      return [];
    }

    // Build dependent_of[B] = [A, ...] (B is a prerequisite for A) and
    // prereqCount[A] = how many prerequisites A still has.
    $dependentOf = [];
    $prereqCount = array_fill_keys(array_keys($byKey), 0);

    foreach ($graph['edges'] ?? [] as $edge) {
      $sourceKey = (string) ($edge['source_entity_type'] ?? '') . ':' . (string) ($edge['source_uuid'] ?? '');
      $targetKey = (string) ($edge['target_entity_type'] ?? '') . ':' . (string) ($edge['target_uuid'] ?? '');
      if (!isset($byKey[$sourceKey], $byKey[$targetKey])) {
        // Edges that leave the package set are irrelevant for ordering.
        continue;
      }
      if ($sourceKey === $targetKey) {
        // Self-reference is not an ordering constraint.
        continue;
      }
      $dependentOf[$targetKey][] = $sourceKey;
      $prereqCount[$sourceKey]++;
    }

    $queue = [];
    foreach ($prereqCount as $key => $count) {
      if ($count === 0) {
        $queue[] = $key;
      }
    }

    $ordered = [];
    while ($queue !== []) {
      $current = array_shift($queue);
      $ordered[] = $byKey[$current];
      foreach ($dependentOf[$current] ?? [] as $dependent) {
        $prereqCount[$dependent]--;
        if ($prereqCount[$dependent] === 0) {
          $queue[] = $dependent;
        }
      }
    }

    // Anything left has a cycle; append in arbitrary key order.
    if (count($ordered) < count($byKey)) {
      foreach ($byKey as $key => $item) {
        if (!in_array($item, $ordered, TRUE)) {
          $ordered[] = $item;
        }
      }
    }
    return $ordered;
  }

  /**
   * This site's own projection hash for an entity, if it has one.
   *
   * Read after the save, so it reflects what the apply produced. Indexing
   * runs inline on entity save and the projection shares the applier's
   * database connection, so the value is current inside the transaction.
   *
   * NULL when the projection has no row — an entity type outside the
   * graph's configured scope, which is legitimate. The caller then falls
   * back to the packaged hash, keeping the previous behaviour for exactly
   * the cases where there is no local hash to prefer.
   */
  private function localHashFor(string $entityType, string $uuid): ?string {
    $rows = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entityType,
      'uuid' => $uuid,
    ]);
    $row = reset($rows);
    if ($row === FALSE || !isset($row['content_hash'])) {
      return NULL;
    }
    $hash = (string) $row['content_hash'];
    return $hash === '' ? NULL : $hash;
  }

  /**
   * Short prose for the abort reason when canApply() is FALSE.
   */
  private function summarizeUnappliable(ImportPlan $plan): string {
    if (!$plan->validation['valid']) {
      return 'Package validation failed: ' . implode('; ', $plan->validation['errors']);
    }
    if (!$plan->preflight['passed']) {
      $codes = array_unique(array_column($plan->preflight['findings'], 'code'));
      return 'Structural preflight failed: ' . implode(', ', $codes);
    }
    $blocking = array_filter($plan->items, static fn (ImportPlanItem $i): bool => $i->status->isBlocking());
    if ($blocking !== []) {
      $first = reset($blocking);
      return sprintf(
        '%d plan item(s) carry blocking status, including %s:%s -> %s',
        count($blocking),
        $first->entityType,
        $first->uuid,
        $first->status->value,
      );
    }
    return 'Plan is not applyable.';
  }

  /**
   * Calls the progress callback with the item's row metadata.
   */
  private function emitProgress(?callable $progress, int $processed, int $total, ImportPlanItem $item): void {
    if ($progress === NULL) {
      return;
    }
    $progress($processed, $total, [
      'entity_type' => $item->entityType,
      'uuid' => $item->uuid,
      'bundle' => $item->bundle,
      'label' => NULL,
    ]);
  }

}
