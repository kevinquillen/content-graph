<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb;

use ArangoDBClient\Connection;
use ArangoDBClient\ConnectionOptions;
use ArangoDBClient\UpdatePolicy;
use Drupal\Core\Site\Settings;

/**
 * Builds an ArangoDB Connection from Drupal's $settings array.
 *
 * Connection details live in settings.php under
 * $settings['content_graph_arangodb'] so per-environment values
 * don't ride through config-sync. Mirrors the pattern the Neo4j
 * submodule uses for its own client.
 *
 * Expected settings shape:
 * @code
 * $settings['content_graph_arangodb'] = [
 *   'endpoint' => 'tcp://arangodb:8529',
 *   'username' => 'content_graph',
 *   'password' => getenv('ARANGODB_PASSWORD'),
 *   'database' => 'content_graph',
 * ];
 * @endcode
 */
final class ArangoDbClientFactory {

  /**
   * Builds a configured ArangoDB Connection from $settings.
   *
   * Returns a NullArangoDbClient rather than NULL when unconfigured.
   *
   * A Symfony service cannot be NULL. Returning it made the container
   * inject NULL wherever this service was wired, and Drush's
   * ReverseContainer walks constructor arguments to map a command back to
   * its service ID, so every Drush command on the site failed. A real
   * object that is deliberately not a Connection keeps the container happy
   * while making misconfiguration impossible to mistake for success.
   */
  public static function fromSettings(Settings $settings): Connection|NullArangoDbClient {
    $config = $settings::get('content_graph_arangodb');
    if (!is_array($config) || empty($config['endpoint'])) {
      return new NullArangoDbClient();
    }
    return new Connection([
      ConnectionOptions::OPTION_ENDPOINT => (string) $config['endpoint'],
      ConnectionOptions::OPTION_AUTH_USER => (string) ($config['username'] ?? ''),
      ConnectionOptions::OPTION_AUTH_PASSWD => (string) ($config['password'] ?? ''),
      ConnectionOptions::OPTION_AUTH_TYPE => 'Basic',
      ConnectionOptions::OPTION_DATABASE => (string) ($config['database'] ?? '_system'),
      // OPTION_TIMEOUT is deprecated in favour of these two. One `timeout`
      // setting still drives both, since a caller has no reason to care
      // that the client separates them.
      ConnectionOptions::OPTION_CONNECT_TIMEOUT => (int) ($config['timeout'] ?? 30),
      ConnectionOptions::OPTION_REQUEST_TIMEOUT => (int) ($config['timeout'] ?? 30),
      ConnectionOptions::OPTION_UPDATE_POLICY => UpdatePolicy::LAST,
      ConnectionOptions::OPTION_CREATE => FALSE,
    ]);
  }

}
