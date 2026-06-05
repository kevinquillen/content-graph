<?php

declare(strict_types=1);

namespace Drupal\content_graph\Commands;

use Drupal\content_graph\Inventory\InventoryGeneratorInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\Table;

/**
 * Drush surface for the page-builder inventory report.
 *
 * Thin wrapper around InventoryGenerator. Same logic + same data
 * shape backs the UI controller at
 * `/admin/config/content-graph/inventory`; this command exists
 * for scripted / CI use.
 */
final class InventoryCommands extends DrushCommands {

  public function __construct(
    private readonly InventoryGeneratorInterface $generator,
  ) {
    parent::__construct();
  }

  /**
   * Reports usage of a page-builder data model across the site.
   *
   * Read-only. Same data + structure as the UI report at
   * /admin/config/content-graph/inventory.
   *
   * @usage drush content-graph:inventory
   *   Prompt for the builder and run its report.
   * @usage drush content-graph:inventory --builder=site_studio
   *   Skip the prompt; run the Site Studio report directly.
   */
  #[CLI\Command(name: 'content-graph:inventory', aliases: ['cginv'])]
  #[CLI\Option(name: 'builder', description: 'Skip the prompt; one of: layout_builder, paragraphs, site_studio, canvas.')]
  public function inventory(array $options = ['builder' => self::REQ]): int {
    $supported = $this->generator->getSupportedBuilders();
    $builderId = $options['builder'] !== self::REQ ? (string) $options['builder'] : NULL;

    if ($builderId === NULL) {
      $chosenLabel = $this->io()->choice(
        'Which page builder to inventory?',
        array_values($supported),
        array_values($supported)[0],
      );
      $builderId = array_search($chosenLabel, $supported, TRUE);
    }
    if (!isset($supported[$builderId])) {
      $this->logger()->error(sprintf(
        'Unknown builder "%s". Supported: %s',
        $builderId,
        implode(', ', array_keys($supported)),
      ));
      return DrushCommands::EXIT_FAILURE;
    }
    if (!$this->generator->isAvailable($builderId)) {
      $this->logger()->error(sprintf(
        '%s is not available — the underlying Drupal module is not installed. Enable it and rebuild the graph (drush cgr) before running this inventory.',
        $supported[$builderId],
      ));
      return DrushCommands::EXIT_FAILURE;
    }

    $report = $this->generator->generate($builderId);
    $this->io()->title($report->builderLabel . ' inventory');
    foreach ($report->sections as $section) {
      $this->io()->section($section->title);
      if ($section->summary !== NULL) {
        $this->io()->writeln($section->summary);
      }
      if ($section->isEmpty()) {
        $this->io()->writeln('<comment>(no rows)</comment>');
        continue;
      }
      $table = new Table($this->output());
      $table->setHeaders($section->headers);
      $table->setRows($section->rows);
      $table->render();
    }
    return DrushCommands::EXIT_SUCCESS;
  }

}
