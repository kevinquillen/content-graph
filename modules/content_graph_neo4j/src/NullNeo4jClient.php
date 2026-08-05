<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j;

/**
 * Stands in for the Neo4j client when no connection is configured.
 *
 * A Symfony service cannot be NULL. Returning NULL from the factory made
 * the container hand NULL wherever `@content_graph_neo4j.client` was
 * injected, and Drush's ReverseContainer walks a command's constructor
 * arguments to map it back to a service ID, so generateServiceIdHash()
 * threw on the NULL. That broke *every* Drush command on a site with this
 * module enabled but unconfigured, including `pm:install`, which is how it
 * was found: an unrelated module could not be installed.
 *
 * Deliberately not implementing ClientInterface. Nothing should be able to
 * call run() on this and get silence; consumers ask isConfigured() and
 * skip. A null object that quietly accepted queries would turn a
 * misconfiguration into data that never arrives, which is the outcome the
 * original exception existed to prevent.
 */
final class NullNeo4jClient {

  /**
   * Whether this stands in for a real client.
   */
  public function isConfigured(): bool {
    return FALSE;
  }

}
