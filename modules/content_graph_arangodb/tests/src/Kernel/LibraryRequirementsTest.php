<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_arangodb\Kernel;

use Drupal\content_graph_arangodb\Install\Requirements\ContentGraphArangodbRequirements;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the check for the ArangoDB client library.
 *
 * The drupal/content_graph package only suggests the library, so nothing
 * stops a site enabling this module without it. The check refuses the
 * install and flags it on the status page instead of the first sync failing.
 */
#[Group('content_graph_arangodb')]
#[RunTestsInSeparateProcesses]
final class LibraryRequirementsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_graph', 'content_graph_arangodb', 'system', 'user'];

  /**
   * With the library present there is nothing to report.
   */
  public function testPresentLibraryReportsNothing(): void {
    $this->assertSame([], ContentGraphArangodbRequirements::getRequirements());
  }

  /**
   * A missing library is an error, naming the package to require.
   */
  public function testMissingLibraryIsAnError(): void {
    $requirements = ContentGraphArangodbRequirements::check('Drupal\\content_graph_arangodb\\NoSuchLibraryClass');

    $this->assertCount(1, $requirements);
    $requirement = reset($requirements);
    $this->assertSame(RequirementSeverity::Error, $requirement['severity']);
    $this->assertStringContainsString('composer require', (string) $requirement['description']);
  }

  /**
   * The status page asks the same check.
   */
  public function testStatusPageRunsTheCheck(): void {
    $implementations = [];
    $this->container->get('module_handler')->invokeAllWith('runtime_requirements', static function (callable $hook, string $module) use (&$implementations): void {
      $implementations[] = $module;
    });

    $this->assertContains('content_graph_arangodb', $implementations);
  }

}
