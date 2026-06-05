<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Commands;

use Drupal\content_graph_canvas_migration\Integrity\AcknowledgementRepositoryInterface;
use Drupal\content_graph_canvas_migration\Integrity\DropRecord;
use Drupal\content_graph_canvas_migration\Integrity\IntegrityScore;
use Drupal\content_graph_canvas_migration\Integrity\IntegrityStatus;
use Drupal\content_graph_canvas_migration\Integrity\IntegrityVerifierInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\Table;

/**
 * Operator surface for Phase 6.5 integrity verification.
 *
 * Four commands grouped here because they share state (the
 * acknowledgement repository) and target the same audit workflow:
 *
 * - `canvas-migrate:verify` — runs the verifier and prints results
 * - `canvas-migrate:acknowledge` — signs off on a drop class
 * - `canvas-migrate:revoke` — removes an acknowledgement
 * - `canvas-migrate:list-acknowledgements` — dumps the ack table
 *
 * Exit codes are designed for CI gating: verify exits non-zero
 * when any page has unacknowledged drops, FAIL status, or is
 * NOT_MIGRATED. A `drush canvas-migrate:verify --all` step in a
 * deploy pipeline blocks the deploy when integrity drops are
 * pending operator sign-off.
 */
final class CanvasMigrationVerifyCommands extends DrushCommands {

  /**
   * Migrate API id of the canvas migration. Hardcoded for v1 to
   * match the source plugin's hardcoded entity type; generalizes
   * when multi-builder support lands.
   */
  private const string MIGRATION_ID = 'cohesion_to_canvas';

  /**
   * Migrate API map table for the canvas migration. Used by --all
   * to enumerate every source row that's been imported.
   */
  private const string MIGRATE_MAP_TABLE = 'migrate_map_cohesion_to_canvas';

  public function __construct(
    private readonly IntegrityVerifierInterface $verifier,
    private readonly AcknowledgementRepositoryInterface $acknowledgements,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly AccountInterface $currentUser,
  ) {
    parent::__construct();
  }

  /**
   * Verifies converted canvas_page entities against their source.
   *
   * Re-walks each source cohesion_layout via the same TreeConverter
   * the original migration used, compares to the persisted target,
   * and reports per-page integrity status. Drops with persisted
   * operator acknowledgements lift status from DROPS_PRESENT to
   * ACKNOWLEDGED.
   *
   * @usage drush canvas-migrate:verify
   *   Verify every converted source. Default for CI workflows.
   * @usage drush canvas-migrate:verify --filter=drops
   *   Show only rows that need operator attention.
   * @usage drush canvas-migrate:verify aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa
   *   Verify one specific cohesion_layout by UUID.
   */
  #[CLI\Command(name: 'canvas-migrate:verify', aliases: ['cgcmv'])]
  #[CLI\Argument(name: 'sourceUuid', description: 'Cohesion layout UUID to verify. Omit to verify all migrated sources.')]
  #[CLI\Option(name: 'filter', description: 'Filter shown rows: clean | drops | acknowledged | fail | not_migrated | all (default).')]
  #[CLI\Option(name: 'show-drops', description: 'Print the per-drop signature lines below each non-clean row.')]
  public function verify(?string $sourceUuid = NULL, array $options = ['filter' => 'all', 'show-drops' => FALSE]): int {
    $filter = is_string($options['filter']) ? strtolower((string) $options['filter']) : 'all';
    $showDrops = (bool) $options['show-drops'];

    $uuids = $sourceUuid !== NULL
      ? [$sourceUuid]
      : $this->enumerateMigratedUuids();

    if ($uuids === []) {
      $this->io()->warning('No migrated sources found. Run `drush migrate:import cohesion_to_canvas` first.');
      return DrushCommands::EXIT_FAILURE;
    }

    $scores = $this->verifier->verifyMany($uuids);
    $filtered = $this->applyFilter($scores, $filter);

    $this->renderTable($filtered, $showDrops);

    return $this->computeExitCode($scores);
  }

  /**
   * Records an operator acknowledgement of a drop class.
   *
   * @usage drush canvas-migrate:acknowledge unmapped_instance:cpt_legacy
   *   Acknowledge that cpt_legacy has no Canvas equivalent.
   * @usage drush canvas-migrate:acknowledge dropped_field:cpt_hero:fld-1 --note='moving to theme css'
   *   Acknowledge with an explanatory note.
   */
  #[CLI\Command(name: 'canvas-migrate:acknowledge', aliases: ['cgcma'])]
  #[CLI\Argument(name: 'signature', description: 'Drop signature to acknowledge (from `verify --show-drops` output).')]
  #[CLI\Option(name: 'note', description: 'Optional explanatory note for the audit log.')]
  public function acknowledge(string $signature, array $options = ['note' => '']): int {
    $note = is_string($options['note']) && $options['note'] !== '' ? $options['note'] : NULL;
    $ack = $this->acknowledgements->acknowledge(
      signature: $signature,
      uid: (int) $this->currentUser->id(),
      note: $note,
    );
    $this->io()->success(sprintf(
      'Acknowledged %s (uid %d, %s)',
      $ack->signature,
      $ack->acknowledgedByUid,
      date('c', $ack->acknowledgedAt),
    ));
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Removes an acknowledgement. Affected pages return to
   * DROPS_PRESENT on next verify.
   *
   * @usage drush canvas-migrate:revoke unmapped_instance:cpt_legacy
   *   Reverse a previous acknowledgement.
   */
  #[CLI\Command(name: 'canvas-migrate:revoke', aliases: ['cgcmr'])]
  #[CLI\Argument(name: 'signature', description: 'Drop signature to revoke.')]
  public function revoke(string $signature): int {
    if (!$this->acknowledgements->isAcknowledged($signature)) {
      $this->io()->warning(sprintf('No acknowledgement found for %s — nothing to revoke.', $signature));
      return DrushCommands::EXIT_SUCCESS;
    }
    $this->acknowledgements->revoke($signature);
    $this->io()->success(sprintf('Revoked acknowledgement for %s', $signature));
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Lists every active acknowledgement, most recent first.
   *
   * @usage drush canvas-migrate:list-acknowledgements
   *   See what's currently signed off.
   */
  #[CLI\Command(name: 'canvas-migrate:list-acknowledgements', aliases: ['cgcmla'])]
  public function listAcknowledgements(): int {
    $rows = $this->acknowledgements->all();
    if ($rows === []) {
      $this->io()->writeln('<comment>(no acknowledgements)</comment>');
      return DrushCommands::EXIT_SUCCESS;
    }
    $table = new Table($this->output());
    $table->setHeaders(['Signature', 'By uid', 'At', 'Note']);
    foreach ($rows as $ack) {
      $table->addRow([
        $ack->signature,
        (string) $ack->acknowledgedByUid,
        date('c', $ack->acknowledgedAt),
        $ack->note ?? '',
      ]);
    }
    $table->render();
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Lists every source uuid that has a row in the migration map.
   *
   * @return list<string>
   */
  private function enumerateMigratedUuids(): array {
    if (!$this->database->schema()->tableExists(self::MIGRATE_MAP_TABLE)) {
      return [];
    }
    $ids = $this->database->select(self::MIGRATE_MAP_TABLE, 'm')
      ->fields('m', ['sourceid1'])
      ->execute()
      ->fetchCol();
    if ($ids === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('cohesion_layout');
    $entities = $storage->loadMultiple($ids);
    return array_values(array_map(
      static fn ($entity): string => (string) $entity->uuid(),
      $entities,
    ));
  }

  /**
   * @param list<IntegrityScore> $scores
   *
   * @return list<IntegrityScore>
   */
  private function applyFilter(array $scores, string $filter): array {
    $match = match ($filter) {
      'clean' => fn (IntegrityScore $s): bool => $s->status === IntegrityStatus::CLEAN,
      'drops' => fn (IntegrityScore $s): bool => $s->status === IntegrityStatus::DROPS_PRESENT,
      'acknowledged' => fn (IntegrityScore $s): bool => $s->status === IntegrityStatus::ACKNOWLEDGED,
      'fail' => fn (IntegrityScore $s): bool => $s->status === IntegrityStatus::FAIL,
      'not_migrated' => fn (IntegrityScore $s): bool => $s->status === IntegrityStatus::NOT_MIGRATED,
      default => static fn (): bool => TRUE,
    };
    return array_values(array_filter($scores, $match));
  }

  /**
   * @param list<IntegrityScore> $scores
   */
  private function renderTable(array $scores, bool $showDrops): void {
    if ($scores === []) {
      $this->io()->writeln('<comment>(no rows match filter)</comment>');
      return;
    }
    $table = new Table($this->output());
    $table->setHeaders(['Source UUID', 'Target UUID', 'Status', 'Score', 'Drops', 'Error']);
    foreach ($scores as $score) {
      $table->addRow([
        substr($score->sourceUuid, 0, 13) . '…',
        $score->targetUuid !== NULL ? substr($score->targetUuid, 0, 13) . '…' : '—',
        $score->status->value,
        (string) $score->score,
        (string) count($score->drops),
        $score->error ?? '',
      ]);
      if ($showDrops) {
        foreach ($score->drops as $drop) {
          \assert($drop instanceof DropRecord);
          $table->addRow([
            '',
            '',
            sprintf('  %s%s', $drop->signature, $drop->acknowledged ? ' ✓' : ''),
            '',
            $drop->kind,
            substr($drop->reason, 0, 60),
          ]);
        }
      }
    }
    $table->render();
  }

  /**
   * Returns SUCCESS only when every score is in a passing state
   * (CLEAN or ACKNOWLEDGED). Anything else gates a CI deploy.
   *
   * @param list<IntegrityScore> $scores
   */
  private function computeExitCode(array $scores): int {
    foreach ($scores as $score) {
      if (!$score->status->isPassing()) {
        return DrushCommands::EXIT_FAILURE;
      }
    }
    return DrushCommands::EXIT_SUCCESS;
  }

}
