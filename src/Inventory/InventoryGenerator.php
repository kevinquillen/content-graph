<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Default inventory generator.
 *
 * One method per supported builder; each produces a list of
 * InventorySections that the Drush command + UI controller both
 * render. The per-builder logic stays here; the surfaces (drush /
 * controller) stay thin.
 *
 * Reads go through the graph projection, on whichever connection holds
 * it, rather than loading every entity. Counts describe current content
 * only: tombstoned and trashed entities are left out, and composite
 * children such as paragraphs and inline blocks count only when a
 * current revision of a live host uses them (CurrentUsageResolver).
 * Component placements are read from the structure each page builder
 * stores (ComponentPlacements), never by pattern-matching the JSON text.
 *
 * Site Studio's own usage index, coh_usage, lives in Drupal's default
 * database and is read from there.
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
   * Resolves which composite children current content uses.
   */
  private CurrentUsageResolver $usage;

  /**
   * Constructs an InventoryGenerator.
   *
   * @param \Drupal\content_graph\GraphDatabaseInterface $graphDatabase
   *   The graph projection, possibly on its own connection.
   * @param \Drupal\Core\Database\Connection $database
   *   Drupal's default database, for Site Studio's usage index.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager, to find Canvas component tree fields.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param object|null $customComponents
   *   Site Studio's custom.components discovery service, or NULL when
   *   cohesion_elements is not installed. Left untyped because the
   *   class only exists once Site Studio is present.
   */
  public function __construct(
    private GraphDatabaseInterface $graphDatabase,
    private Connection $database,
    private EntityTypeManagerInterface $entityTypeManager,
    private EntityFieldManagerInterface $entityFieldManager,
    private ModuleHandlerInterface $moduleHandler,
    private ?object $customComponents = NULL,
  ) {
    $this->usage = new CurrentUsageResolver($graphDatabase->connection());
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
    $summary = count($enabledBundles) . ' bundle/view-mode pairs have Layout Builder enabled.';

    if ($this->entityTypeManager->hasDefinition('block_content')) {
      $inUse = $this->usage->usedBy('block_content', 'layout_inline_block');
      $counts = $this->countByBundle('block_content', array_keys($inUse));
      $summary .= sprintf(
        ' %d inline blocks are placed in current layouts, out of %d block_content entities indexed.',
        array_sum($counts),
        $this->countLive('block_content'),
      );
      $sections[] = $this->frequencySection(
        title: 'Inline blocks by bundle',
        counts: $counts,
        summary: 'Inline blocks placed in the current revision of a live layout. Blocks kept only by old revisions, and reusable blocks, are not counted.',
      );
    }

    array_unshift($sections, new InventorySection(
      title: 'Bundles with Layout Builder enabled',
      headers: ['Entity type / bundle / view mode'],
      rows: array_map(static fn ($b) => [$b], $enabledBundles),
      summary: $summary,
    ));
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

    $inUse = $this->usage->usedBy('paragraph');
    $counts = $this->countByBundle('paragraph', array_keys($inUse));
    $indexed = $this->countLive('paragraph');
    $sections[] = $this->frequencySection(
      title: 'Paragraphs by type',
      counts: $counts,
      summary: sprintf(
        '%d paragraphs are used by current content, across %d types. %d more are indexed but not used: kept by old revisions, removed from their host, held by deleted or trashed content, or nested in one of those.',
        array_sum($counts),
        count($counts),
        max(0, $indexed - array_sum($counts)),
      ),
    );

    $hosts = [];
    foreach ($inUse as $placements) {
      foreach ($placements as $placement) {
        $key = $placement['source_entity_type'] . ':' . $placement['field_name'];
        $hosts[$key] = ($hosts[$key] ?? 0) + 1;
      }
    }
    $sections[] = $this->frequencySection(
      title: 'Host entity types referencing paragraphs',
      counts: $hosts,
      summary: count($hosts) . ' distinct (entity_type, field_name) pairs hold paragraphs in current content. Counts are paragraphs held, once per host however many revisions or translations it has.',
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

    // A layout counts when a current revision of a live host uses it. One
    // left behind by an old revision or a deleted host still has its row.
    $layouts = array_keys($this->usage->usedBy('cohesion_layout'));
    $componentContent = $this->entityTypeManager->hasDefinition('component_content')
      ? $this->liveUuids('component_content')
      : [];

    // Both entity types carry a json_values blob in Site Studio, and the
    // preflight counts references across both. Keeping the same coverage
    // here stops the orphan diff below from reporting a component as
    // unused when its only usage sits inside a component_content.
    $componentCounts = [];
    $documents = [
      ...$this->documents('cohesion_layout', $layouts),
      ...$this->documents('component_content', $componentContent),
    ];
    foreach ($documents as $document) {
      foreach ($this->jsonValueStrings($document, 'json_values') as $json) {
        foreach (ComponentPlacements::fromSiteStudioJsonValues($json) as $id) {
          $componentCounts[$id] = ($componentCounts[$id] ?? 0) + 1;
        }
      }
    }
    $sections[] = $this->frequencySection(
      title: 'Components in use (frequency)',
      counts: $componentCounts,
      summary: sprintf('%d cohesion_layout in current content + %d component_content entities. %d distinct components placed.', count($layouts), count($componentContent), count($componentCounts)),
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
    $patternCount = $this->entityTypeManager->hasDefinition('pattern')
      ? count($this->entityTypeManager->getStorage('pattern')->loadMultiple())
      : 0;

    // Any entity type can carry a component tree, not only canvas_page.
    $treeTypes = array_keys($this->entityFieldManager->getFieldMapByFieldType(ComponentPlacements::CANVAS_TREE_FIELD_TYPE));
    if (!in_array('canvas_page', $treeTypes, TRUE)) {
      $treeTypes[] = 'canvas_page';
    }

    $componentCounts = [];
    $versions = [];
    $entities = 0;
    foreach ($treeTypes as $entityTypeId) {
      foreach ($this->documents($entityTypeId) as $document) {
        $decoded = json_decode($document, TRUE);
        if (!is_array($decoded)) {
          continue;
        }

        $placements = ComponentPlacements::fromCanvasDocument($decoded);
        $entities += $placements === [] ? 0 : 1;
        foreach ($placements as $placement) {
          $id = $placement['component_id'];
          $componentCounts[$id] = ($componentCounts[$id] ?? 0) + 1;
          if ($placement['component_version'] !== '') {
            $versions[$id][$placement['component_version']] = TRUE;
          }
        }
      }
    }

    $drifting = array_filter($versions, static fn (array $seen): bool => count($seen) > 1);
    $sections[] = $this->frequencySection(
      title: 'Components in use (frequency)',
      counts: $componentCounts,
      summary: sprintf(
        '%d entities hold component trees (%s); %d Pattern entities. %d distinct components placed. %d of them are placed at more than one version.',
        $entities,
        implode(', ', $treeTypes),
        $patternCount,
        count($componentCounts),
        count($drifting),
      ),
    );

    if ($this->entityTypeManager->hasDefinition('component')) {
      $configured = array_map(strval(...), array_keys($this->entityTypeManager->getStorage('component')->loadMultiple()));
      $referenced = array_map(strval(...), array_keys($componentCounts));
      $orphans = array_values(array_diff($configured, $referenced));
      sort($orphans);
      $sections[] = new InventorySection(
        title: 'Orphan components (configured but unused)',
        headers: ['component_id'],
        rows: array_map(static fn ($id) => [$id], $orphans),
        summary: sprintf(
          '%d configured, %d placed in content, %d not placed in content. Measured from content only: a component used solely in a Pattern, page region or content template is listed here.',
          count($configured),
          count(array_intersect($configured, $referenced)),
          count($orphans),
        ),
      );
    }
    return $sections;
  }

  /**
   * Counts live projection rows of a type.
   */
  private function countLive(string $entityTypeId): int {
    return (int) $this->liveRows($entityTypeId)->countQuery()->execute()->fetchField();
  }

  /**
   * Returns the UUIDs of live projection rows of a type.
   *
   * @return list<string>
   *   The UUIDs.
   */
  private function liveUuids(string $entityTypeId): array {
    return array_map(strval(...), $this->liveRows($entityTypeId)->fields('e', ['uuid'])->execute()->fetchCol());
  }

  /**
   * Counts the given entities of a type by bundle.
   *
   * @param string $entityTypeId
   *   The entity type.
   * @param list<string> $uuids
   *   The UUIDs to count.
   *
   * @return array<string, int>
   *   Counts keyed by bundle.
   */
  private function countByBundle(string $entityTypeId, array $uuids): array {
    $counts = [];
    foreach (array_chunk($uuids, 1000) as $chunk) {
      $rows = $this->liveRows($entityTypeId)
        ->fields('e', ['bundle'])
        ->condition('uuid', $chunk, 'IN')
        ->execute();
      foreach ($rows as $row) {
        $bundle = $row->bundle ?: '(none)';
        $counts[$bundle] = ($counts[$bundle] ?? 0) + 1;
      }
    }

    return $counts;
  }

  /**
   * Returns the stored documents of live rows of a type.
   *
   * @param string $entityTypeId
   *   The entity type.
   * @param list<string>|null $uuids
   *   Only these entities, or NULL for every live row of the type.
   *
   * @return list<string>
   *   The raw documents.
   */
  private function documents(string $entityTypeId, ?array $uuids = NULL): array {
    $chunks = $uuids === NULL ? [NULL] : array_chunk($uuids, 1000);

    $documents = [];
    foreach ($chunks as $chunk) {
      $query = $this->liveRows($entityTypeId)->fields('e', ['document'])->isNotNull('document');
      if ($chunk !== NULL) {
        $query->condition('uuid', $chunk, 'IN');
      }
      foreach ($query->execute()->fetchCol() as $document) {
        $documents[] = (string) $document;
      }
    }

    return $documents;
  }

  /**
   * Starts a query over a type's projection rows, leaving out the dead.
   *
   * Tombstoned rows describe entities that no longer exist, and trashed
   * ones content an editor has deleted. Neither is in use.
   */
  private function liveRows(string $entityTypeId): SelectInterface {
    return $this->graphDatabase->connection()->select('content_graph_entity', 'e')
      ->condition('e.entity_type', $entityTypeId)
      ->condition('e.deleted', 0)
      ->condition('e.trashed', 0);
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
