<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Commands;

use Symfony\Component\Console\Helper\Table;
use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for content_graph staging.
 */
final class StagingCommands extends DrushCommands {

  public function __construct(
    private readonly StagingDispatcherInterface $dispatcher,
    private readonly DispatchLogInterface $dispatchLog,
  ) {
    parent::__construct();
  }

  /**
   * Dispatches one or more entities to a remote destination.
   *
   * @param string $destination_id
   *   Remote destination machine name (see
   *   /admin/config/services/content-graph/destinations).
   * @param array<int, string> $uuids
   *   One or more entity UUIDs to send.
   * @param array<string, mixed> $options
   *   Drush options: 'entity-type' (entity type ID applied to every
   *   UUID, default 'node') and 'note' (text forwarded to the remote
   *   import job).
   *
   * @usage drush content-graph:dispatch prod_eu 11111111-1111-1111-1111-111111111111
   *   Send one node to the prod_eu destination.
   * @usage drush content-graph:dispatch acme_staging uuid-1 uuid-2 --entity-type=node --note='RC build'
   *   Send two nodes with a custom note.
   */
  #[CLI\Command(name: 'content-graph:dispatch', aliases: ['cgds'])]
  #[CLI\Argument(name: 'destination_id', description: 'StagingDestination machine name.')]
  #[CLI\Argument(name: 'uuids', description: 'One or more entity UUIDs.')]
  #[CLI\Option(name: 'entity-type', description: 'Entity type ID for all UUIDs (default: node).')]
  #[CLI\Option(name: 'note', description: 'Note attached to the remote import job.')]
  public function dispatch(
    string $destination_id,
    array $uuids,
    array $options = ['entity-type' => 'node', 'note' => self::REQ],
  ): int {
    if ($uuids === []) {
      $this->logger()->error('At least one UUID is required.');
      return DrushCommands::EXIT_FAILURE;
    }
    $entityType = (string) ($options['entity-type'] ?? 'node');
    $note = $options['note'] !== self::REQ ? (string) $options['note'] : NULL;

    $roots = [];
    foreach ($uuids as $uuid) {
      $roots[] = ['entity_type' => $entityType, 'uuid' => $uuid];
    }

    try {
      $result = $this->dispatcher->dispatch($roots, $destination_id, $note);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->logger()->error('Dispatch failed before push: ' . $e->getMessage());
      return DrushCommands::EXIT_FAILURE;
    }

    if (!$result->isSuccess()) {
      $this->logger()->error(sprintf('Push to %s failed: %s', $destination_id, $result->error ?? 'unknown'));
      return DrushCommands::EXIT_FAILURE;
    }
    $this->logger()->success(sprintf(
      'Dispatched %d entit%s to %s. Remote job: %s. Package: %s.',
      count($roots),
      count($roots) === 1 ? 'y' : 'ies',
      $destination_id,
      $result->remoteJobUuid,
      $result->packageUuid,
    ));
    if ($result->statusUrl !== NULL) {
      $this->logger()->notice('Status URL: ' . $result->statusUrl);
    }
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Lists the most-recent dispatches.
   */
  #[CLI\Command(name: 'content-graph:dispatch-log', aliases: ['cgdl'])]
  #[CLI\Option(name: 'limit', description: 'How many rows to display (max 500).')]
  public function dispatchLog(array $options = ['limit' => 25]): void {
    $limit = max(1, min(500, (int) ($options['limit'] ?? 25)));
    $rows = $this->dispatchLog->recent($limit);
    if ($rows === []) {
      $this->output()->writeln('No dispatches recorded.');
      return;
    }
    $table = new Table($this->output());
    $table->setHeaders(['ID', 'When', 'Destination', 'Status', 'Roots', 'Bytes', 'Job UUID']);
    foreach ($rows as $r) {
      $table->addRow([
        $r['id'],
        date('Y-m-d H:i:s', (int) $r['dispatched_at']),
        $r['destination_id'],
        $r['status'],
        $r['root_count'],
        $r['bytes_uploaded'],
        $r['remote_job_uuid'] ?: '—',
      ]);
    }
    $table->render();
  }

}
