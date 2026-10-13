<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb\Hook;

use Drupal\content_graph_arangodb\Install\Requirements\ContentGraphArangodbRequirements;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Reports a missing ArangoDB client library on the status page.
 *
 * Covers a library removed after the module was installed, which the
 * install-time check cannot see.
 */
final class ArangoDbRequirementsHooks {

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return ContentGraphArangodbRequirements::getRequirements();
  }

}
