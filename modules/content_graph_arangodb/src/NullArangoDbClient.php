<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb;

/**
 * Stands in for the ArangoDB connection when none is configured.
 *
 * See NullNeo4jClient: a Symfony service cannot be NULL, and injecting
 * NULL breaks Drush's ReverseContainer for every command on the site.
 *
 * Deliberately not extending Connection, so nothing can execute a query
 * against it and silently get nothing back.
 */
final class NullArangoDbClient {

  /**
   * Whether this stands in for a real connection.
   */
  public function isConfigured(): bool {
    return FALSE;
  }

}
