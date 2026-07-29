<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j;

use Drupal\Core\Site\Settings;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface;

/**
 * Builds a Neo4j client from Drupal's $settings array.
 *
 * Connection details live in settings.php under
 * $settings['content_graph_neo4j'] rather than the $databases array because
 * Drupal's database abstraction is SQL-shaped and offers no benefit over the
 * Neo4j-native Bolt/HTTP client.
 *
 * Expected settings shape:
 * @code
 * $settings['content_graph_neo4j'] = [
 *   'uri' => 'bolt://neo4j.internal:7687',
 *   'username' => 'content_graph',
 *   'password' => getenv('NEO4J_PASSWORD'),
 *   'database' => 'neutral',
 * ];
 * @endcode
 */
final class Neo4jClientFactory {

  /**
   * Builds a configured Neo4j client from $settings.
   *
   * Throws RuntimeException when the connection block is missing or
   * incomplete so misconfiguration fails loudly at first use instead
   * of silently no-op'ing every sync attempt.
   */
  public static function fromSettings(Settings $settings): ClientInterface {
    $config = $settings::get('content_graph_neo4j');
    if (!is_array($config) || empty($config['uri'])) {
      throw new \RuntimeException(
        'Neo4j connection not configured. Set $settings["content_graph_neo4j"] '
        . 'in settings.php with at least a "uri" key (e.g. bolt://host:7687).'
      );
    }
    $auth = Authenticate::basic(
      (string) ($config['username'] ?? ''),
      (string) ($config['password'] ?? ''),
    );
    return ClientBuilder::create()
      ->withDriver('default', (string) $config['uri'], $auth)
      ->withDefaultDriver('default')
      ->build();
  }

}
