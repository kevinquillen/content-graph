<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j\Hook;

use Drupal\content_graph_neo4j\Install\Requirements\ContentGraphNeo4jRequirements;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Reports a missing Neo4j client library on the status page.
 *
 * Covers a library removed after the module was installed, which the
 * install-time check cannot see.
 */
final class Neo4jRequirementsHooks {

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return ContentGraphNeo4jRequirements::getRequirements();
  }

}
