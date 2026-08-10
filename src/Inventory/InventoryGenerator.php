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

  /**
   * Site Studio template types, matched against coh_usage.requires_type.
   */
  private const TEMPLATE_USAGE_TYPES = [
    'cohesion_content_templates',
    'cohesion_master_templates',
    'cohesion_menu_templates',
    'cohesion_view_templates',
  ];

  /**
   * Constructs an InventoryGenerator.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param object|null $customComponents
   *   Site Studio's custom.components discovery service, or NULL when
   *   cohesion_elements is not installed. Left untyped because the
   *   class only exists once Site Studio is present.
   */
  public function __construct(
    private Connection $database,
    private EntityTypeManagerInterface $entityTypeManager,
    private ModuleHandlerInterface $moduleHandler,
    private ?object $customComponents = NULL,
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
      }
    }
    $sections[] = $this->frequencySection(
      title: 'Components in use (frequency)',
      counts: $componentCounts,
      summary: sprintf('%d cohesion_layout + %d component_content entities indexed. %d distinct components used.', $layoutCount, $ccCount, count($componentCounts)),
    );
    $sections[] = $this->cohesionUsageSection('Custom style references', ['cohesion_custom_style']);
    $sections[] = $this->cohesionUsageSection('Template references', self::TEMPLATE_USAGE_TYPES);

    $orphanSection = $this->orphanComponentSection($componentCounts);
    if ($orphanSection !== NULL) {
      $sections[] = $orphanSection;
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
   * Builds the orphan component section.
   *
   * Content placements alone are not usage. A component can be
   * referenced from a master template, a menu template, a helper or
   * another component, none of which live in a cohesion_layout blob,
   * so diffing against content reported site chrome (global header,
   * footer, skip link) as unused. The Site Studio usage index covers
   * every reference kind, so it decides orphan status when present.
   *
   * @param array<string, int> $contentCounts
   *   Component placement counts harvested from content json_values.
   *
   * @return \Drupal\content_graph\Inventory\InventorySection|null
   *   The section, or NULL when components are not registered.
   */
  private function orphanComponentSection(array $contentCounts): ?InventorySection {
    if (!$this->entityTypeManager->hasDefinition('cohesion_component')) {
      return NULL;
    }
    $components = $this->entityTypeManager->getStorage('cohesion_component')->loadMultiple();
    $configured = array_map(strval(...), array_keys($components));
    $inContent = array_map(strval(...), array_keys($contentCounts));

    $referenced = $this->componentUsageFromIndex($components);
    $orphans = array_values(array_diff($configured, $referenced ?? $inContent));
    sort($orphans);

    $summary = sprintf(
      '%d configured, %d referenced, %d never referenced.',
      count($configured),
      count($configured) - count($orphans),
      count($orphans),
    );
    $summary .= $referenced === NULL
      ? ' Measured from content only: the Site Studio usage index is unavailable, so components used solely in templates or helpers are listed here incorrectly.'
      : ' Measured from the Site Studio usage index, so template, helper and component-to-component references count as usage.';

    // A componentId in content that matches no component config is not
    // automatically broken: modules and themes define custom components
    // in code, and those never have config. Separate the two so a
    // legitimate code-defined component is not reported as a fault.
    $codeDefined = array_values(array_intersect($inContent, $this->codeDefinedComponentIds()));
    sort($codeDefined);
    $undefined = array_values(array_diff($inContent, $configured, $codeDefined));
    sort($undefined);
    if ($codeDefined !== []) {
      $summary .= sprintf(
        ' %d componentId(s) in content are code-defined custom components, not config: %s.',
        count($codeDefined),
        $this->abbreviateList($codeDefined),
      );
    }
    if ($undefined !== []) {
      $summary .= sprintf(
        ' %d componentId(s) in content match neither config nor a code-defined component and are broken references: %s.',
        count($undefined),
        $this->abbreviateList($undefined),
      );
    }

    return new InventorySection(
      title: 'Orphan components (configured but unused)',
      headers: ['componentId'],
      rows: array_map(static fn ($id) => [$id], $orphans),
      summary: $summary,
    );
  }

  /**
   * Lists component IDs that modules or themes define in code.
   *
   * Site Studio discovers these from MACHINE_NAME.custom_component.yml
   * files in an extension's custom_components directory, so they never
   * exist as cohesion_component config and carry no coh_usage rows.
   * Content placing one is valid.
   *
   * @return list<string>
   *   Code-defined component IDs, empty when discovery is unavailable.
   */
  private function codeDefinedComponentIds(): array {
    if ($this->customComponents === NULL || !method_exists($this->customComponents, 'getComponents')) {
      return [];
    }
    $components = $this->customComponents->getComponents();
    return is_array($components) ? array_map(strval(...), array_keys($components)) : [];
  }

  /**
   * Renders an ID list for a summary line, capped so it stays readable.
   *
   * @param list<string> $ids
   *   The identifiers to render.
   * @param int $limit
   *   Maximum number of identifiers to name before eliding the rest.
   */
  private function abbreviateList(array $ids, int $limit = 10): string {
    return implode(', ', array_slice($ids, 0, $limit)) . (count($ids) > $limit ? ', ...' : '');
  }

  /**
   * Resolves referenced component IDs from the Site Studio usage index.
   *
   * @param array<string, \Drupal\Core\Entity\EntityInterface> $components
   *   Configured components keyed by component ID.
   *
   * @return list<string>|null
   *   Referenced component IDs, or NULL when the index is unavailable.
   */
  private function componentUsageFromIndex(array $components): ?array {
    if (!$this->database->schema()->tableExists('coh_usage')) {
      return NULL;
    }
    $idByUuid = [];
    foreach ($components as $id => $entity) {
      $idByUuid[(string) $entity->uuid()] = (string) $id;
    }
    $referenced = [];
    $rows = $this->database->select('coh_usage', 'u')
      ->fields('u', ['requires_uuid'])
      ->condition('requires_type', 'cohesion_component')
      ->execute();
    foreach ($rows as $row) {
      $id = $idByUuid[(string) $row->requires_uuid] ?? NULL;
      if ($id !== NULL) {
        $referenced[$id] = TRUE;
      }
    }
    return array_keys($referenced);
  }

  /**
   * Counts Site Studio usages recorded against the given target types.
   *
   * Custom style and template usage is deliberately NOT read from the
   * graph projection: neither identifier appears anywhere in a layout's
   * json_values blob, so no amount of sweeping the canvas JSON can
   * recover it. Site Studio records these in its own dependency index,
   * coh_usage, keyed by UUID on both sides, and that table is the only
   * source of truth for them.
   *
   * @param string $title
   *   The section title.
   * @param list<string> $types
   *   Values matched against both coh_usage.requires_type and the
   *   config entity type IDs loaded to resolve UUIDs to labels.
   */
  private function cohesionUsageSection(string $title, array $types): InventorySection {
    if (!$this->database->schema()->tableExists('coh_usage')) {
      return new InventorySection(
        title: $title,
        headers: ['Status'],
        rows: [['Site Studio usage index (coh_usage) is not present on this site.']],
      );
    }

    $counts = [];
    $rows = $this->database->select('coh_usage', 'u')
      ->fields('u', ['requires_uuid'])
      ->condition('requires_type', $types, 'IN')
      ->execute();
    foreach ($rows as $row) {
      $uuid = (string) $row->requires_uuid;
      if ($uuid !== '') {
        $counts[$uuid] = ($counts[$uuid] ?? 0) + 1;
      }
    }

    $entries = $this->configEntriesByUuid($types);
    $named = [];
    $unresolved = 0;
    $referencedByType = [];
    foreach ($counts as $uuid => $count) {
      $entry = $entries[$uuid] ?? NULL;
      if ($entry === NULL) {
        // A usage row outliving its config entity means the index is
        // stale. Surface it rather than dropping the count, otherwise
        // the totals silently disagree with the rows shown.
        $unresolved++;
        $named[sprintf('(missing config: %s)', $uuid)] = $count;
        continue;
      }
      $named[$entry['label']] = ($named[$entry['label']] ?? 0) + $count;
      $referencedByType[$entry['type']] = ($referencedByType[$entry['type']] ?? 0) + 1;
    }

    $configuredByType = [];
    foreach ($entries as $entry) {
      $configuredByType[$entry['type']] = ($configuredByType[$entry['type']] ?? 0) + 1;
    }

    // Report per type rather than one pooled total. Pooling made the
    // template section read "333 configured, 11 referenced", which
    // implies 322 dead templates when the bulk of them are content
    // templates that are never referenced by design.
    $parts = [];
    foreach ($configuredByType as $entityTypeId => $configured) {
      $parts[] = sprintf('%s %d/%d', $entityTypeId, $referencedByType[$entityTypeId] ?? 0, $configured);
    }
    $summary = 'Referenced/configured: ' . implode(', ', $parts) . '.';
    if (isset($configuredByType['cohesion_content_templates'])) {
      $summary .= ' Content templates bind to an entity view display instead of being referenced, so a zero there is expected and does not mean unused.';
    }
    if ($unresolved > 0) {
      $summary .= sprintf(' %d usage row target(s) no longer resolve to config.', $unresolved);
    }
    return $this->frequencySection($title, $named, $summary);
  }

  /**
   * Maps config entity UUIDs to a display identifier and their type.
   *
   * The usage index stores UUIDs, but Site Studio machine names for
   * custom styles are opaque hashes, so the label carries the meaning.
   * The type comes back alongside it so callers spanning several
   * config entity types can report each one separately.
   *
   * @param list<string> $entityTypeIds
   *   The config entity type IDs to load.
   *
   * @return array<string, array{type: string, label: string}>
   *   Type and display identifier, keyed by entity UUID.
   */
  private function configEntriesByUuid(array $entityTypeIds): array {
    $entries = [];
    foreach ($entityTypeIds as $entityTypeId) {
      if (!$this->entityTypeManager->hasDefinition($entityTypeId)) {
        continue;
      }
      foreach ($this->entityTypeManager->getStorage($entityTypeId)->loadMultiple() as $id => $entity) {
        $uuid = (string) $entity->uuid();
        if ($uuid === '') {
          continue;
        }
        $label = (string) $entity->label();
        $entries[$uuid] = [
          'type' => $entityTypeId,
          'label' => ($label !== '' && $label !== (string) $id)
            ? sprintf('%s (%s)', $label, $id)
            : (string) $id,
        ];
      }
    }
    return $entries;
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
