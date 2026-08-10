<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Default inventory generator.
 *
 * One method per supported builder; each produces a list of
 * InventorySections that the Drush command + UI controller both
 * render. The per-builder logic stays here; the surfaces (drush /
 * controller) stay thin.
 *
 * All reads go through the graph projection where possible
 * (`content_graph_entity` + `content_graph_edge`), much cheaper
 * at scale than loading every entity. Where the projection
 * doesn't carry what we need (componentId frequency from
 * json_values, for example), we sweep the stored document with
 * inline regex; same regex shape as the Site Studio preflight.
 *
 * Fields whose own value is a JSON string (Site Studio's
 * json_values) must be decoded out of the document first. See
 * jsonValueStrings(). Fields with real columns (Canvas'
 * `components`) sit in the document as native JSON and are swept
 * directly.
 */
final readonly class InventoryGenerator implements InventoryGeneratorInterface {

  /**
   * Map of supported builder id → (label, drupal module id).
   */
  private const BUILDERS = [
    'layout_builder' => ['label' => 'Layout Builder', 'module' => 'layout_builder'],
    'paragraphs' => ['label' => 'Paragraphs', 'module' => 'paragraphs'],
    'site_studio' => ['label' => 'Site Studio (Cohesion)', 'module' => 'cohesion'],
    'canvas' => ['label' => 'Drupal Canvas', 'module' => 'canvas'],
  ];

  public function __construct(
    private Connection $database,
    private EntityTypeManagerInterface $entityTypeManager,
    private ModuleHandlerInterface $moduleHandler,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedBuilders(): array {
    $out = [];
    foreach (self::BUILDERS as $id => $cfg) {
      $out[$id] = $cfg['label'];
    }
    return $out;
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(string $builderId): bool {
    if (!isset(self::BUILDERS[$builderId])) {
      return FALSE;
    }
    return $this->moduleHandler->moduleExists(self::BUILDERS[$builderId]['module']);
  }

  /**
   * {@inheritdoc}
   */
  public function generate(string $builderId): InventoryReport {
    if (!isset(self::BUILDERS[$builderId])) {
      throw new \InvalidArgumentException(sprintf(
        'Unknown builder "%s". Supported: %s',
        $builderId,
        implode(', ', array_keys(self::BUILDERS)),
      ));
    }
    $sections = match ($builderId) {
      'layout_builder' => $this->sectionsForLayoutBuilder(),
      'paragraphs' => $this->sectionsForParagraphs(),
      'site_studio' => $this->sectionsForSiteStudio(),
      'canvas' => $this->sectionsForCanvas(),
    };
    return new InventoryReport(
      builderId: $builderId,
      builderLabel: self::BUILDERS[$builderId]['label'],
      sections: $sections,
    );
  }

  /**
   * Builds the Layout Builder inventory sections.
   *
   * @return list<InventorySection>
   *   The inventory sections describing Layout Builder usage.
   */
  private function sectionsForLayoutBuilder(): array {
    $sections = [];
    $displays = $this->entityTypeManager->getStorage('entity_view_display')->loadMultiple();
    $enabledBundles = [];
    foreach ($displays as $display) {
      if (!empty($display->getThirdPartySettings('layout_builder')['enabled'])) {
        $enabledBundles[] = sprintf(
          '%s / %s / %s',
          $display->getTargetEntityTypeId(),
          $display->getTargetBundle(),
          $display->getMode(),
        );
      }
    }
    sort($enabledBundles);
    $sections[] = new InventorySection(
      title: 'Bundles with Layout Builder enabled',
      headers: ['Entity type / bundle / view mode'],
      rows: array_map(static fn ($b) => [$b], $enabledBundles),
      summary: count($enabledBundles) . ' bundle/view-mode pairs have Layout Builder enabled.',
    );

    if ($this->entityTypeManager->hasDefinition('block_content')) {
      $blockCount = (int) $this->database->select('content_graph_entity', 'e')
        ->condition('entity_type', 'block_content')
        ->countQuery()->execute()->fetchField();
      $byBundle = $this->database->select('content_graph_entity', 'e')
        ->fields('e', ['bundle'])
        ->condition('entity_type', 'block_content')
        ->execute()
        ->fetchAll(FetchAs::Associative);
      $counts = [];
      foreach ($byBundle as $row) {
        $bundle = $row['bundle'] ?: '(none)';
        $counts[$bundle] = ($counts[$bundle] ?? 0) + 1;
      }
      $sections[] = $this->frequencySection('Inline blocks by bundle', $counts);
      $sections[0] = new InventorySection(
        title: $sections[0]->title,
        headers: $sections[0]->headers,
        rows: $sections[0]->rows,
        summary: $sections[0]->summary . ' ' . $blockCount . ' block_content entities indexed.',
      );
    }
    return $sections;
  }

  /**
   * Builds the Paragraphs inventory sections.
   *
   * @return list<InventorySection>
   *   The inventory sections describing Paragraphs usage.
   */
  private function sectionsForParagraphs(): array {
    $sections = [];
    if (!$this->entityTypeManager->hasDefinition('paragraph')) {
      return [new InventorySection('Paragraphs', ['Status'], [['paragraph entity type not registered']])];
    }
    $total = (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', 'paragraph')
      ->countQuery()->execute()->fetchField();
    $byBundle = $this->database->select('content_graph_entity', 'e')
      ->fields('e', ['bundle'])
      ->condition('entity_type', 'paragraph')
      ->execute()
      ->fetchAll(FetchAs::Associative);
    $counts = [];
    foreach ($byBundle as $row) {
      $bundle = $row['bundle'] ?: '(none)';
      $counts[$bundle] = ($counts[$bundle] ?? 0) + 1;
    }
    $sections[] = $this->frequencySection(
      title: 'Paragraphs by type',
      counts: $counts,
      summary: sprintf('%d total paragraph entities indexed across %d distinct types.', $total, count($counts)),
    );

    $hostRows = $this->database->select('content_graph_edge', 'e')
      ->fields('e', ['source_entity_type', 'field_name'])
      ->condition('target_entity_type', 'paragraph')
      ->execute()
      ->fetchAll(FetchAs::Associative);
    $hosts = [];
    foreach ($hostRows as $row) {
      $key = $row['source_entity_type'] . ':' . $row['field_name'];
      $hosts[$key] = ($hosts[$key] ?? 0) + 1;
    }
    $sections[] = $this->frequencySection(
      title: 'Host entity types referencing paragraphs',
      counts: $hosts,
      summary: count($hosts) . ' distinct (entity_type, field_name) pairs reference paragraphs.',
    );
    return $sections;
  }

  /**
   * Builds the Site Studio inventory sections.
   *
   * @return list<InventorySection>
   *   The inventory sections describing Site Studio usage.
   */
  private function sectionsForSiteStudio(): array {
    $sections = [];
    if (!$this->entityTypeManager->hasDefinition('cohesion_layout')) {
      return [new InventorySection('Site Studio', ['Status'], [['cohesion_layout entity type not registered']])];
    }
    $layoutCount = (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', 'cohesion_layout')
      ->countQuery()->execute()->fetchField();
    $ccCount = $this->entityTypeManager->hasDefinition('component_content')
      ? (int) $this->database->select('content_graph_entity', 'e')
        ->condition('entity_type', 'component_content')
        ->countQuery()->execute()->fetchField()
      : 0;

    $componentCounts = [];
    $styleCounts = [];
    $templateCounts = [];
    // Both entity types carry a json_values blob in Site Studio, and the
    // preflight counts references across both. Keeping the same coverage
    // here stops the orphan diff below from reporting a component as
    // unused when its only usage sits inside a component_content.
    $jsonValueTypes = ['cohesion_layout'];
    if ($this->entityTypeManager->hasDefinition('component_content')) {
      $jsonValueTypes[] = 'component_content';
    }
    $rows = $this->database->select('content_graph_entity', 'e')
      ->fields('e', ['document'])
      ->condition('entity_type', $jsonValueTypes, 'IN')
      ->execute();
    foreach ($rows as $row) {
      foreach ($this->jsonValueStrings($row->document, 'json_values') as $json) {
        preg_match_all('/"componentId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $json, $cm);
        foreach ($cm[1] as $id) {
          $componentCounts[$id] = ($componentCounts[$id] ?? 0) + 1;
        }
        preg_match_all('/"styleId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $json, $sm);
        foreach ($sm[1] as $id) {
          $styleCounts[$id] = ($styleCounts[$id] ?? 0) + 1;
        }
        preg_match_all('/"templateId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $json, $tm);
        foreach ($tm[1] as $id) {
          $templateCounts[$id] = ($templateCounts[$id] ?? 0) + 1;
        }
      }
    }
    $sections[] = $this->frequencySection(
      title: 'Components in use (frequency)',
      counts: $componentCounts,
      summary: sprintf('%d cohesion_layout + %d component_content entities indexed. %d distinct components used.', $layoutCount, $ccCount, count($componentCounts)),
    );
    $sections[] = $this->frequencySection('Custom style references', $styleCounts);
    $sections[] = $this->frequencySection('Template references', $templateCounts);

    if ($this->entityTypeManager->hasDefinition('cohesion_component')) {
      $configured = array_keys($this->entityTypeManager->getStorage('cohesion_component')->loadMultiple());
      $referenced = array_keys($componentCounts);
      $orphans = array_diff($configured, $referenced);
      sort($orphans);
      $sections[] = new InventorySection(
        title: 'Orphan components (configured but unused)',
        headers: ['componentId'],
        rows: array_map(static fn ($id) => [$id], $orphans),
        summary: sprintf('%d configured, %d referenced, %d orphans.', count($configured), count($referenced), count($orphans)),
      );
    }
    return $sections;
  }

  /**
   * Builds the Canvas inventory sections.
   *
   * @return list<InventorySection>
   *   The inventory sections describing Canvas usage.
   */
  private function sectionsForCanvas(): array {
    $sections = [];
    if (!$this->entityTypeManager->hasDefinition('canvas_page')) {
      return [new InventorySection('Canvas', ['Status'], [['canvas_page entity type not registered']])];
    }
    $pageCount = (int) $this->database->select('content_graph_entity', 'e')
      ->condition('entity_type', 'canvas_page')
      ->countQuery()->execute()->fetchField();
    $patternCount = $this->entityTypeManager->hasDefinition('pattern')
      ? count($this->entityTypeManager->getStorage('pattern')->loadMultiple())
      : 0;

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
    $sections[] = $this->frequencySection(
      title: 'Components in use (frequency)',
      counts: $componentCounts,
      summary: sprintf('%d canvas_page + %d Pattern entities. %d distinct components referenced. %d distinct component_versions in content.', $pageCount, $patternCount, count($componentCounts), count($versionCounts)),
    );

    if ($this->entityTypeManager->hasDefinition('component')) {
      $configured = array_keys($this->entityTypeManager->getStorage('component')->loadMultiple());
      $referenced = array_keys($componentCounts);
      $orphans = array_diff($configured, $referenced);
      sort($orphans);
      $sections[] = new InventorySection(
        title: 'Orphan components (configured but unused)',
        headers: ['component_id'],
        rows: array_map(static fn ($id) => [$id], $orphans),
        summary: sprintf('%d configured, %d referenced, %d orphans.', count($configured), count($referenced), count($orphans)),
      );
    }
    return $sections;
  }

  /**
   * Extracts one field's raw string values out of a stored document.
   *
   * The projection stores the entity payload as JSON, so a field whose
   * own value is itself a JSON string arrives escaped inside the
   * document: the stored bytes read `\"componentId\":\"cpt_x\"`, not
   * `"componentId":"cpt_x"`. Sweeping the document text directly never
   * matches, because the quote the pattern expects after the key is
   * preceded by a backslash. Decoding first yields the same unescaped
   * string the Site Studio preflight matches against.
   *
   * @param mixed $document
   *   The raw `document` column value.
   * @param string $fieldName
   *   The normalized field name to read values from.
   *
   * @return list<string>
   *   The non-empty string values, one per field delta.
   */
  private function jsonValueStrings(mixed $document, string $fieldName): array {
    if (!is_string($document) || $document === '') {
      return [];
    }
    $decoded = json_decode($document, TRUE);
    if (!is_array($decoded)) {
      return [];
    }
    $items = $decoded['fields'][$fieldName]['values'] ?? NULL;
    if (!is_array($items)) {
      return [];
    }
    $values = [];
    foreach ($items as $item) {
      $value = is_array($item) ? ($item['value'] ?? NULL) : $item;
      if (is_string($value) && $value !== '') {
        $values[] = $value;
      }
    }
    return $values;
  }

  /**
   * Renders a map of identifier counts as a frequency section.
   *
   * Rows are sorted from the highest count to the lowest.
   *
   * @param string $title
   *   The section title.
   * @param array<string, int> $counts
   *   Occurrence counts keyed by identifier.
   * @param string|null $summary
   *   Optional summary prose. Defaults to a distinct-count summary.
   * @param int $limit
   *   Maximum number of rows to include.
   */
  private function frequencySection(string $title, array $counts, ?string $summary = NULL, int $limit = 50): InventorySection {
    arsort($counts);
    $top = array_slice($counts, 0, $limit, TRUE);
    $rows = [];
    foreach ($top as $name => $count) {
      $rows[] = [$name, $count];
    }
    if ($summary === NULL && $counts !== []) {
      $summary = count($counts) . ' distinct.';
    }
    return new InventorySection(
      title: $title,
      headers: ['Identifier', 'Count'],
      rows: $rows,
      summary: $summary,
    );
  }

}
