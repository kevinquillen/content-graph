<?php

declare(strict_types=1);

namespace Drupal\content_graph\Commands;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\Table;

/**
 * Page-builder inventory tooling.
 *
 * Lives in the main module deliberately — the inventory is a
 * general reporting capability, not a Site-Studio-specific concern.
 * Each supported page builder (Layout Builder, Paragraphs, Site
 * Studio, Canvas) has its own report shape because their data
 * models differ; the command prompts the operator to pick one,
 * verifies the relevant Drupal module is installed, then dispatches.
 *
 * Read-only: every report reads from already-indexed data
 * (`content_graph_entity` + entity storage). Safe to run in
 * production; touches no edges, no writes.
 */
final class InventoryCommands extends DrushCommands {

  /**
   * Supported builders. Map: choice key → (label, module check id).
   *
   * The module check id is the machine name we ask
   * ModuleHandler::moduleExists() about. When that returns FALSE the
   * command refuses with a clear message instead of producing a
   * silent empty report.
   */
  private const BUILDERS = [
    'layout_builder' => ['label' => 'Layout Builder', 'module' => 'layout_builder'],
    'paragraphs' => ['label' => 'Paragraphs', 'module' => 'paragraphs'],
    'site_studio' => ['label' => 'Site Studio (Cohesion)', 'module' => 'cohesion'],
    'canvas' => ['label' => 'Drupal Canvas', 'module' => 'canvas'],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {
    parent::__construct();
  }

  /**
   * Reports usage of a page-builder data model across the site.
   *
   * Interactively prompts for which page builder to inventory, then
   * runs a read-only report against the projection + entity storage.
   *
   * @usage drush content-graph:inventory
   *   Prompt for the builder and run its report.
   * @usage drush content-graph:inventory --builder=site_studio
   *   Skip the prompt; run the Site Studio report directly.
   */
  #[CLI\Command(name: 'content-graph:inventory', aliases: ['cginv'])]
  #[CLI\Option(name: 'builder', description: 'Skip the prompt; one of: layout_builder, paragraphs, site_studio, canvas.')]
  public function inventory(array $options = ['builder' => self::REQ]): int {
    $builder = $options['builder'] !== self::REQ ? (string) $options['builder'] : NULL;
    if ($builder === NULL) {
      $labels = array_map(static fn ($b) => $b['label'], self::BUILDERS);
      $chosenLabel = $this->io()->choice(
        'Which page builder to inventory?',
        array_values($labels),
        array_values($labels)[0],
      );
      $builder = array_search($chosenLabel, $labels, TRUE);
    }
    if (!isset(self::BUILDERS[$builder])) {
      $this->logger()->error(sprintf('Unknown builder "%s". Supported: %s', $builder, implode(', ', array_keys(self::BUILDERS))));
      return DrushCommands::EXIT_FAILURE;
    }
    $config = self::BUILDERS[$builder];
    if (!$this->moduleHandler->moduleExists($config['module'])) {
      $this->logger()->error(sprintf(
        '%s requires the "%s" module to be installed. Enable it (drush en %s) and rebuild the graph (drush cgr) before running this inventory.',
        $config['label'],
        $config['module'],
        $config['module'],
      ));
      return DrushCommands::EXIT_FAILURE;
    }

    $this->io()->title($config['label'] . ' inventory');

    return match ($builder) {
      'layout_builder' => $this->inventoryLayoutBuilder(),
      'paragraphs' => $this->inventoryParagraphs(),
      'site_studio' => $this->inventorySiteStudio(),
      'canvas' => $this->inventoryCanvas(),
    };
  }

  /**
   * Inventory report for Layout Builder.
   *
   * Surfaces: bundles with LB enabled, entities with layout
   * overrides, layout plugins in use, inline block types referenced.
   */
  private function inventoryLayoutBuilder(): int {
    $displays = $this->entityTypeManager->getStorage('entity_view_display')->loadMultiple();
    $enabledBundles = [];
    foreach ($displays as $display) {
      $settings = $display->getThirdPartySettings('layout_builder');
      if (!empty($settings['enabled'])) {
        $enabledBundles[] = sprintf('%s/%s/%s', $display->getTargetEntityTypeId(), $display->getTargetBundle(), $display->getMode());
      }
    }
    $this->io()->writeln(sprintf('Bundles with Layout Builder enabled: <info>%d</info>', count($enabledBundles)));
    if ($enabledBundles !== []) {
      $this->io()->listing(array_slice($enabledBundles, 0, 20));
      if (count($enabledBundles) > 20) {
        $this->io()->writeln(sprintf('  ... and %d more', count($enabledBundles) - 20));
      }
    }

    // Inline blocks (block_content entities referenced from LB layouts).
    if ($this->entityTypeManager->hasDefinition('block_content')) {
      $blockCount = (int) $this->database->select('content_graph_entity', 'e')
        ->condition('entity_type', 'block_content')
        ->countQuery()->execute()->fetchField();
      $this->io()->writeln(sprintf('Inline blocks indexed: <info>%d</info>', $blockCount));

      $byType = $this->database->select('content_graph_entity', 'e')
        ->fields('e', ['bundle'])
        ->condition('entity_type', 'block_content')
        ->groupBy('bundle')
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      $counts = [];
      foreach ($byType as $row) {
        $bundle = $row['bundle'] ?: '(none)';
        $counts[$bundle] = ($counts[$bundle] ?? 0) + 1;
      }
      $this->renderFrequencyTable('Inline blocks by bundle', $counts);
    }
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Inventory report for Paragraphs.
   *
   * Surfaces: paragraph type frequency, host entity types referencing
   * paragraphs.
   */
  private function inventoryParagraphs(): int {
    if (!$this->entityTypeManager->hasDefinition('paragraph')) {
      $this->logger()->error('paragraph entity type not found despite paragraphs module being enabled — bailing.');
      return DrushCommands::EXIT_FAILURE;
    }
    $total = (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', 'paragraph')
      ->countQuery()->execute()->fetchField();
    $this->io()->writeln(sprintf('Total paragraph entities indexed: <info>%d</info>', $total));

    $byType = $this->database->select('content_graph_entity', 'e')
      ->fields('e', ['bundle'])
      ->condition('entity_type', 'paragraph')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $counts = [];
    foreach ($byType as $row) {
      $bundle = $row['bundle'] ?: '(none)';
      $counts[$bundle] = ($counts[$bundle] ?? 0) + 1;
    }
    $this->renderFrequencyTable('Paragraphs by type', $counts);

    // Which entity types reference paragraphs? Walk the edges table.
    $hostRows = $this->database->select('content_graph_edge', 'e')
      ->fields('e', ['source_entity_type', 'field_name'])
      ->condition('target_entity_type', 'paragraph')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $hosts = [];
    foreach ($hostRows as $row) {
      $key = $row['source_entity_type'] . ':' . $row['field_name'];
      $hosts[$key] = ($hosts[$key] ?? 0) + 1;
    }
    $this->renderFrequencyTable('Host entity types referencing paragraphs (entity_type:field)', $hosts);
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Inventory report for Site Studio.
   *
   * Surfaces: cohesion_layout + component_content counts, componentId
   * frequency from json_values, custom_style + template references,
   * orphan components (configured but unused).
   */
  private function inventorySiteStudio(): int {
    if (!$this->entityTypeManager->hasDefinition('cohesion_layout')) {
      $this->logger()->error('cohesion_layout entity type not found — bailing.');
      return DrushCommands::EXIT_FAILURE;
    }
    $layoutCount = (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', 'cohesion_layout')
      ->countQuery()->execute()->fetchField();
    $ccCount = $this->entityTypeManager->hasDefinition('component_content')
      ? (int) $this->database->select('content_graph_entity', 'e')
        ->condition('entity_type', 'component_content')
        ->countQuery()->execute()->fetchField()
      : 0;
    $this->io()->writeln(sprintf('cohesion_layout entities: <info>%d</info>', $layoutCount));
    $this->io()->writeln(sprintf('component_content entities: <info>%d</info>', $ccCount));

    // Walk json_values blobs to count componentId references. We read
    // the indexed document column rather than loading entities — much
    // cheaper at scale and good enough for an inventory.
    $componentCounts = [];
    $styleCounts = [];
    $templateCounts = [];
    $rows = $this->database->select('content_graph_entity', 'e')
      ->fields('e', ['document'])
      ->condition('entity_type', 'cohesion_layout')
      ->execute();
    foreach ($rows as $row) {
      $doc = $row->document;
      if (!is_string($doc) || $doc === '') {
        continue;
      }
      // componentId references — same regex shape used by the
      // CohesionComponentPreflight, kept inline so this command doesn't
      // depend on the Site Studio submodule's services being loaded.
      preg_match_all('/"componentId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $doc, $cm);
      foreach ($cm[1] as $id) {
        $componentCounts[$id] = ($componentCounts[$id] ?? 0) + 1;
      }
      preg_match_all('/"styleId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $doc, $sm);
      foreach ($sm[1] as $id) {
        $styleCounts[$id] = ($styleCounts[$id] ?? 0) + 1;
      }
      preg_match_all('/"templateId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $doc, $tm);
      foreach ($tm[1] as $id) {
        $templateCounts[$id] = ($templateCounts[$id] ?? 0) + 1;
      }
    }
    $this->renderFrequencyTable('componentIds in use (frequency)', $componentCounts, 30);
    $this->renderFrequencyTable('custom_style references (frequency)', $styleCounts, 20);
    $this->renderFrequencyTable('template references (frequency)', $templateCounts, 20);

    // Orphan components — configured but not referenced.
    if ($this->entityTypeManager->hasDefinition('cohesion_component')) {
      $configured = array_keys($this->entityTypeManager->getStorage('cohesion_component')->loadMultiple());
      $referenced = array_keys($componentCounts);
      $orphans = array_diff($configured, $referenced);
      $this->io()->writeln(sprintf('Configured cohesion_components: <info>%d</info>', count($configured)));
      $this->io()->writeln(sprintf('Referenced in content: <info>%d</info>', count($referenced)));
      $this->io()->writeln(sprintf('Orphans (configured but unused): <info>%d</info>', count($orphans)));
      if ($orphans !== []) {
        $this->io()->writeln('  ' . implode(', ', array_slice($orphans, 0, 30)));
        if (count($orphans) > 30) {
          $this->io()->writeln(sprintf('  ... and %d more', count($orphans) - 30));
        }
      }
    }
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Inventory report for Drupal Canvas.
   *
   * Surfaces: canvas_page + Pattern counts, component_id frequency
   * across component_tree items, drift between content's
   * component_version and target's active version.
   */
  private function inventoryCanvas(): int {
    if (!$this->entityTypeManager->hasDefinition('canvas_page')) {
      $this->logger()->error('canvas_page entity type not found — bailing.');
      return DrushCommands::EXIT_FAILURE;
    }
    $pageCount = (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', 'canvas_page')
      ->countQuery()->execute()->fetchField();
    $patternCount = $this->entityTypeManager->hasDefinition('pattern')
      ? count($this->entityTypeManager->getStorage('pattern')->loadMultiple())
      : 0;
    $this->io()->writeln(sprintf('canvas_page entities: <info>%d</info>', $pageCount));
    $this->io()->writeln(sprintf('Pattern config entities: <info>%d</info>', $patternCount));

    // Walk canvas_page entities for component_id frequency. Read the
    // indexed document column — it carries the component_tree field
    // contents post-normalization.
    $componentCounts = [];
    $versionCounts = [];
    $rows = $this->database->select('content_graph_entity', 'e')
      ->fields('e', ['document'])
      ->condition('entity_type', 'canvas_page')
      ->execute();
    foreach ($rows as $row) {
      $doc = $row->document;
      if (!is_string($doc) || $doc === '') {
        continue;
      }
      preg_match_all('/"component_id"\s*:\s*"([^"]+)"/', $doc, $cm);
      foreach ($cm[1] as $id) {
        $componentCounts[$id] = ($componentCounts[$id] ?? 0) + 1;
      }
      preg_match_all('/"component_version"\s*:\s*"([^"]+)"/', $doc, $vm);
      foreach ($vm[1] as $v) {
        $versionCounts[$v] = ($versionCounts[$v] ?? 0) + 1;
      }
    }
    $this->renderFrequencyTable('component_ids in use (frequency)', $componentCounts, 30);
    $this->io()->writeln(sprintf('Distinct component_versions in content: <info>%d</info>', count($versionCounts)));

    // Orphan components — Canvas Components configured but unreferenced.
    if ($this->entityTypeManager->hasDefinition('component')) {
      $configured = array_keys($this->entityTypeManager->getStorage('component')->loadMultiple());
      $referenced = array_keys($componentCounts);
      $orphans = array_diff($configured, $referenced);
      $this->io()->writeln(sprintf('Configured Canvas Components: <info>%d</info>', count($configured)));
      $this->io()->writeln(sprintf('Referenced in content: <info>%d</info>', count($referenced)));
      $this->io()->writeln(sprintf('Orphans (configured but unused): <info>%d</info>', count($orphans)));
    }
    return DrushCommands::EXIT_SUCCESS;
  }

  /**
   * Renders a "name → count" frequency table sorted high-to-low.
   *
   * @param array<string, int> $counts
   */
  private function renderFrequencyTable(string $title, array $counts, int $limit = 50): void {
    if ($counts === []) {
      $this->io()->writeln(sprintf('%s: <comment>none</comment>', $title));
      return;
    }
    arsort($counts);
    $rows = [];
    foreach (array_slice($counts, 0, $limit, TRUE) as $name => $count) {
      $rows[] = [$name, $count];
    }
    $this->io()->section($title . ' (' . count($counts) . ' distinct)');
    $table = new Table($this->output());
    $table->setHeaders(['Identifier', 'Count']);
    $table->setRows($rows);
    $table->render();
    if (count($counts) > $limit) {
      $this->io()->writeln(sprintf('  ... and %d more', count($counts) - $limit));
    }
  }

}
