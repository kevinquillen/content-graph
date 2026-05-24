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
   * Throws RuntimeException when the connection block is missing or
   * incomplete so misconfiguration fails loudly at first use instead
   * of silently no-op'ing every sync attempt.
   */
  public static function fromSettings(Settings $settings): Connection {
    $config = $settings::get('content_graph_arangodb');
    if (!is_array($config) || empty($config['endpoint'])) {
      throw new \RuntimeException(
        'ArangoDB connection not configured. Set $settings["content_graph_arangodb"] '
        . 'in settings.php with at least an "endpoint" key (e.g. tcp://host:8529).'
      );
    }
    return new Connection([
      ConnectionOptions::OPTION_ENDPOINT => (string) $config['endpoint'],
      ConnectionOptions::OPTION_AUTH_USER => (string) ($config['username'] ?? ''),
      ConnectionOptions::OPTION_AUTH_PASSWD => (string) ($config['password'] ?? ''),
      ConnectionOptions::OPTION_AUTH_TYPE => 'Basic',
      ConnectionOptions::OPTION_DATABASE => (string) ($config['database'] ?? '_system'),
      ConnectionOptions::OPTION_TIMEOUT => (int) ($config['timeout'] ?? 30),
      ConnectionOptions::OPTION_UPDATE_POLICY => UpdatePolicy::LAST,
      ConnectionOptions::OPTION_CREATE => FALSE,
    ]);
  }

}
