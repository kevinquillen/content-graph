<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_neo4j\Unit;

use Drupal\content_graph_neo4j\Neo4jClientFactory;
use Drupal\content_graph_neo4j\NullNeo4jClient;
use Drupal\Core\Site\Settings;
use Laudis\Neo4j\Contracts\ClientInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Neo4j client factory.
 *
 * Covers settings validation paths without touching a real Neo4j
 * server. Connection success/failure against a live Neo4j is tested
 * in the kernel suite (skipped on CI without CONTENT_GRAPH_NEO4J_TEST_URI).
 */
#[Group('content_graph_neo4j')]
final class Neo4jClientFactoryTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    parent::tearDown();
    new Settings([]);
  }

  /**
   * Missing settings yield a null object, not NULL and not an exception.
   *
   * This deliberately reverses the original contract. Throwing here put
   * the failure at *container build*, because this is a factory service,
   * so enabling the module without settings broke every request and every
   * Drush command including ones that never touch Neo4j. `drush
   * php:eval` could not run at all.
   *
   * Returning NULL was the first attempt and was worse: a Symfony service
   * cannot be NULL, and Drush's ReverseContainer walks constructor
   * arguments to map a command back to its service ID, so a NULL there
   * broke *every* Drush command on the site, including `pm:install`. The
   * null object keeps the container coherent.
   *
   * It deliberately does not implement the client interface, so nothing
   * can run a query against it and silently receive nothing. The intent
   * behind the original exception, that misconfiguration must not quietly
   * do nothing, is preserved a layer up: the sync service logs and the
   * Drush commands report.
   */
  public function testMissingSettingsYieldsNullObject(): void {
    $this->assertInstanceOf(NullNeo4jClient::class, Neo4jClientFactory::fromSettings(new Settings([])));
  }

  /**
   * An empty uri is treated the same as absent settings.
   */
  public function testEmptyUriYieldsNullObject(): void {
    $this->assertInstanceOf(NullNeo4jClient::class, Neo4jClientFactory::fromSettings(
      new Settings(['content_graph_neo4j' => ['uri' => '']]),
    ));
  }

  /**
   * A well-formed config builds a client.
   *
   * No connection is attempted yet: laudis builds the driver lazily on first
   * query, so a returned ClientInterface is the success signal we want.
   */
  public function testValidSettingsReturnsClient(): void {
    $settings = new Settings([
      'content_graph_neo4j' => [
        'uri' => 'bolt://localhost:7687',
        'username' => 'neo4j',
        'password' => 'irrelevant-for-build',
      ],
    ]);
    $client = Neo4jClientFactory::fromSettings($settings);
    $this->assertInstanceOf(ClientInterface::class, $client);
  }

}
