<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb\Commands;

use ArangoDBClient\Connection;
use ArangoDBClient\Statement;
use Drupal\content_graph_arangodb\ArangoDbSync;
use Drupal\content_graph_arangodb\ArangoDbSyncInterface;
use Drush\Attributes as CLI;
use Drupal\content_graph_arangodb\NullArangoDbClient;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the ArangoDB sync submodule.
 */
final class ArangoDbCommands extends DrushCommands {

  public function __construct(
    private readonly ArangoDbSyncInterface $sync,
    private readonly Connection|NullArangoDbClient $client,
  ) {
    parent::__construct();
  }

  /**
   * Reports missing configuration instead of failing to construct.
   *
   * The client is NULL when no connection is configured. These commands
   * are the one place a human is directly asking about ArangoDB, so
   * saying so plainly beats an exception, and it keeps every other Drush
   * command working on a site where the module is enabled but not yet
   * pointed anywhere.
   *
   * @return bool
   *   TRUE when there is no client, having already told the user.
   */
  private function notConfigured(): bool {
    if (!$this->client instanceof NullArangoDbClient) {
      return FALSE;
    }
    $this->io()->error('ArangoDB is not configured. Set $settings["content_graph_arangodb"] in settings.php.');
    return TRUE;
  }

  /**
   * Confirms the ArangoDB connection and reports collection stats.
   */
  #[CLI\Command(name: 'content-graph:arangodb-status', aliases: ['cga-st'])]
  public function status(): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    try {
      $smoke = (new Statement($this->client, [
        'query' => 'RETURN 1',
        'bindVars' => [],
      ]))->execute()->getAll();
      if (($smoke[0] ?? NULL) !== 1) {
        $this->io()->error('ArangoDB responded but the smoke query returned an unexpected value.');
        return 1;
      }
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('ArangoDB connection failed: %s', $e->getMessage()));
      return 1;
    }
    $entities = $this->countCollection(ArangoDbSync::COLLECTION_ENTITIES);
    $files = $this->countCollection(ArangoDbSync::COLLECTION_FILES);
    $edges = $this->countCollection(ArangoDbSync::COLLECTION_REFERENCES);
    $this->io()->success('ArangoDB connection ok.');
    $this->io()->writeln(sprintf('Entities:   %d', $entities));
    $this->io()->writeln(sprintf('Files:      %d', $files));
    $this->io()->writeln(sprintf('References: %d', $edges));
    return 0;
  }

  /**
   * Bulk-reconciles entity types from the SQL projection to ArangoDB.
   */
  #[CLI\Command(name: 'content-graph:arangodb-sync', aliases: ['cga-s'])]
  #[CLI\Option(name: 'entity-types', description: 'Comma-separated entity types to reconcile. Default: all.')]
  #[CLI\Option(name: 'no-progress', description: 'Suppress the progress callback.')]
  public function bulkSync(array $options = ['entity-types' => '', 'no-progress' => FALSE]): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    $types = $this->parseEntityTypes((string) ($options['entity-types'] ?? ''));
    $showProgress = !((bool) ($options['no-progress'] ?? FALSE));
    $progress = $showProgress
      ? function (int $current, int $total) {
        $this->io()->writeln(sprintf('  …synced %d entities', $current));
      }
    : NULL;
    $counts = $this->sync->bulkSync($types, $progress);
    $this->io()->success(sprintf(
      'Reconcile complete. entities=%d edges=%d deleted=%d',
      $counts['entities'],
      $counts['edges'],
      $counts['deleted'],
    ));
    return 0;
  }

  /**
   * Drops the module-owned collections and re-runs bulk sync.
   */
  #[CLI\Command(name: 'content-graph:arangodb-rebuild', aliases: ['cga-r'])]
  public function rebuild(): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    if (!$this->io()->confirm('This drops every cg_* collection in ArangoDB and re-syncs from SQL. Continue?', FALSE)) {
      $this->io()->writeln('Aborted.');
      return 1;
    }
    $this->sync->purge();
    $counts = $this->sync->bulkSync([], function (int $current) {
      $this->io()->writeln(sprintf('  …synced %d entities', $current));
    });
    $this->io()->success(sprintf(
      'Rebuild complete. entities=%d edges=%d',
      $counts['entities'],
      $counts['edges'],
    ));
    return 0;
  }

  /**
   * Runs an arbitrary AQL query and pretty-prints the result.
   *
   * Operator escape hatch. Read-only by convention.
   */
  #[CLI\Command(name: 'content-graph:arangodb-query', aliases: ['cga-q'])]
  #[CLI\Argument(name: 'aql', description: 'AQL statement to run.')]
  public function query(string $aql): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    try {
      $statement = new Statement($this->client, [
        'query' => $aql,
        'bindVars' => [],
      ]);
      $rows = $statement->execute()->getAll();
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Query failed: %s', $e->getMessage()));
      return 1;
    }
    if ($rows === []) {
      $this->io()->writeln('(0 rows)');
      return 0;
    }
    // Normalize each row to a flat associative array of strings for
    // the table renderer. Non-scalar values get JSON-encoded.
    $normalized = [];
    foreach ($rows as $row) {
      $arr = is_object($row) && method_exists($row, 'getAll') ? $row->getAll() : (array) $row;
      $flat = [];
      foreach ($arr as $key => $value) {
        $flat[(string) $key] = is_scalar($value) || $value === NULL
          ? $value
          : json_encode($value, JSON_UNESCAPED_SLASHES);
      }
      $normalized[] = $flat;
    }
    $this->io()->table(array_keys($normalized[0]), array_map('array_values', $normalized));
    return 0;
  }

  /**
   * Counts documents in a collection.
   */
  private function countCollection(string $collection): int {
    try {
      $result = (new Statement($this->client, [
        'query' => 'RETURN LENGTH(@@collection)',
        'bindVars' => ['@collection' => $collection],
      ]))->execute()->getAll();
      return (int) ($result[0] ?? 0);
    }
    catch (\Throwable) {
      return 0;
    }
  }

  /**
   * Parses a comma-separated --entity-types option into a list.
   */
  private function parseEntityTypes(string $raw): array {
    if ($raw === '') {
      return [];
    }
    $parsed = [];
    foreach (explode(',', $raw) as $value) {
      $trimmed = trim($value);
      if ($trimmed !== '') {
        $parsed[] = $trimmed;
      }
    }
    return $parsed;
  }

}
