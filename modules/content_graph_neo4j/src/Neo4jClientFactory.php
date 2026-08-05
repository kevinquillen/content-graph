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
   * Builds a Neo4j client, or a NullNeo4jClient when none is configured.
   *
   * Returning NULL rather than throwing is deliberate, and a correction.
   * Throwing here made the failure land at *container build* rather than
   * at first use, because this is a factory service: enabling the module
   * without settings took down every request and every Drush command,
   * including ones that never touch Neo4j. `drush php:eval` could not run
   * at all.
   *
   * The original intent, that misconfiguration should not silently
   * no-op, is kept. Neo4jSync logs an explicit error the first time it is
   * asked to do anything without a client, so the condition is still
   * loud, just no longer fatal to unrelated code.
   */
  public static function fromSettings(Settings $settings): ClientInterface|NullNeo4jClient {
    $config = $settings::get('content_graph_neo4j');
    if (!is_array($config) || empty($config['uri'])) {
      return new NullNeo4jClient();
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
