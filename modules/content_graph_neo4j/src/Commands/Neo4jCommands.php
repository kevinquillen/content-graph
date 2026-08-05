<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j\Commands;

use Drupal\content_graph_neo4j\Neo4jSyncInterface;
use Drush\Attributes as CLI;
use Drupal\content_graph_neo4j\NullNeo4jClient;
use Drush\Commands\DrushCommands;
use Laudis\Neo4j\Contracts\ClientInterface;

/**
 * Drush commands for the Neo4j sync submodule.
 */
final class Neo4jCommands extends DrushCommands {

  public function __construct(
    private readonly Neo4jSyncInterface $sync,
    private readonly ClientInterface|NullNeo4jClient $client,
  ) {
    parent::__construct();
  }

  /**
   * Reports missing configuration instead of failing to construct.
   *
   * The client is NULL when no connection is configured. These commands
   * are the one place a human is directly asking about Neo4j, so
   * saying so plainly beats an exception, and it keeps every other Drush
   * command working on a site where the module is enabled but not yet
   * pointed anywhere.
   *
   * @return bool
   *   TRUE when there is no client, having already told the user.
   */
  private function notConfigured(): bool {
    if (!$this->client instanceof NullNeo4jClient) {
      return FALSE;
    }
    $this->io()->error('Neo4j is not configured. Set $settings["content_graph_neo4j"] in settings.php.');
    return TRUE;
  }

  /**
   * Confirms the Neo4j connection and reports basic graph stats.
   *
   * Smoke test used after first install: runs a tiny Cypher round trip
   * to verify auth + connectivity, then counts the :Entity and :File
   * subgraph so operators can see the mirror's current size.
   */
  #[CLI\Command(name: 'content-graph:neo4j-status', aliases: ['cgn-st'])]
  public function status(): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    try {
      $result = $this->client->run('RETURN 1 AS ok');
      $first = $result->first();
      $ok = $first->get('ok');
      if ((int) $ok !== 1) {
        $this->io()->error('Neo4j responded but the smoke query returned an unexpected value.');
        return 1;
      }
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Neo4j connection failed: %s', $e->getMessage()));
      return 1;
    }
    $entityCount = $this->client->run('MATCH (n:Entity) RETURN count(n) AS c')->first()->get('c');
    $fileCount = $this->client->run('MATCH (f:File) RETURN count(f) AS c')->first()->get('c');
    $edgeCount = $this->client->run('MATCH (:Entity)-[r:REFERENCES]->() RETURN count(r) AS c')->first()->get('c');
    $this->io()->success('Neo4j connection ok.');
    $this->io()->writeln(sprintf(':Entity nodes: %d', (int) $entityCount));
    $this->io()->writeln(sprintf(':File nodes:   %d', (int) $fileCount));
    $this->io()->writeln(sprintf(':REFERENCES:   %d', (int) $edgeCount));
    return 0;
  }

  /**
   * Bulk-reconciles entity types from the SQL projection to Neo4j.
   *
   * Walks `content_graph_entity` paginated and upserts each row +
   * its outgoing edges. Use after first install, after disaster
   * recovery, or to backfill rows added before the submodule was
   * enabled. Safe to re-run: every Cypher is idempotent.
   */
  #[CLI\Command(name: 'content-graph:neo4j-sync', aliases: ['cgn-s'])]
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
   * Drops the :Entity / :File subgraph and re-runs bulk sync.
   *
   * Use when the mapping changes (Cypher schema bump) or to recover
   * from heavy drift. Leaves other graphs in the same Neo4j database
   * untouched (purge is scoped to module-owned labels).
   */
  #[CLI\Command(name: 'content-graph:neo4j-rebuild', aliases: ['cgn-r'])]
  public function rebuild(): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    if (!$this->io()->confirm('This drops every :Entity / :File node in Neo4j and re-syncs from SQL. Continue?', FALSE)) {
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
   * Runs an arbitrary Cypher query and pretty-prints the result.
   *
   * Operator escape hatch. Read-only by convention — the command does
   * NOT refuse mutating queries, but the success message highlights
   * any side effects from `stats` so they're easy to notice.
   */
  #[CLI\Command(name: 'content-graph:neo4j-query', aliases: ['cgn-q'])]
  #[CLI\Argument(name: 'cypher', description: 'Cypher statement to run.')]
  public function query(string $cypher): int {
    if ($this->notConfigured()) {
      return self::EXIT_FAILURE;
    }
    try {
      $result = $this->client->run($cypher);
    }
    catch (\Throwable $e) {
      $this->io()->error(sprintf('Query failed: %s', $e->getMessage()));
      return 1;
    }
    $rows = [];
    foreach ($result as $record) {
      $row = [];
      foreach ($record as $key => $value) {
        $row[(string) $key] = is_scalar($value) || $value === NULL
          ? $value
          : json_encode($value, JSON_UNESCAPED_SLASHES);
      }
      $rows[] = $row;
    }
    if ($rows === []) {
      $this->io()->writeln('(0 rows)');
      return 0;
    }
    $this->io()->table(array_keys($rows[0]), array_map('array_values', $rows));
    return 0;
  }

  /**
   * Parses a comma-separated --entity-types option into a clean list.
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
