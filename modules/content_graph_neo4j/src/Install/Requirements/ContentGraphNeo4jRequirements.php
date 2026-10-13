<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Refuses to install, and reports on the status page, without the client.
 *
 * The Neo4j client library is only suggested by drupal/content_graph, so
 * Composer does not install it, and a site that enables this module without
 * it would otherwise fail on the first sync rather than at install.
 */
final class ContentGraphNeo4jRequirements implements InstallRequirementsInterface {

  /**
   * The class or interface the library provides.
   */
  public const LIBRARY_SYMBOL = 'Laudis\\Neo4j\\Contracts\\ClientInterface';

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    return self::check(self::LIBRARY_SYMBOL);
  }

  /**
   * Builds the requirement for the library providing the given symbol.
   *
   * @param string $symbol
   *   A class or interface the library defines.
   *
   * @return array<string, array<string, mixed>>
   *   An error requirement when the symbol cannot be loaded, otherwise
   *   none.
   */
  public static function check(string $symbol): array {
    if (class_exists($symbol) || interface_exists($symbol)) {
      return [];
    }

    return [
      'content_graph_neo4j_library' => [
        'title' => new TranslatableMarkup('Neo4j client library'),
        'description' => new TranslatableMarkup('The @package library is not installed. Run <code>composer require @package:@version</code>.', [
          '@package' => 'laudis/neo4j-php-client',
          '@version' => '^3',
        ]),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
