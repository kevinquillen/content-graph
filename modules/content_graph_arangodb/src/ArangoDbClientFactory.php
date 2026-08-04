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
   * Returns NULL rather than throwing when unconfigured. Throwing put the
   * failure at container build rather than first use, so enabling the
   * module without settings broke every request, including those that
   * never touch ArangoDB. ArangoDbSync logs instead, keeping the
   * condition loud without being fatal to unrelated code.
   *
   * Formerly: threw RuntimeException when the connection block was
   * missing or
   * incomplete so misconfiguration fails loudly at first use instead
   * of silently no-op'ing every sync attempt.
   */
  public static function fromSettings(Settings $settings): ?Connection {
    $config = $settings::get('content_graph_arangodb');
    if (!is_array($config) || empty($config['endpoint'])) {
      return NULL;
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
