<?php

declare(strict_types=1);

namespace Drupal\content_graph_site_studio\Preflight;

use Drupal\content_graph\Import\ContentPreflightInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Verifies referenced Cohesion config entities exist on the target.
 *
 * Site Studio's json_values blobs reference config entities by
 * machine name:
 *
 * - `"componentId": "cpt_ect_hero"` → `cohesion_component`
 * - References to custom styles, templates, etc. (followed in v2 of
 *   this check; v1 covers components, the most common drift case).
 *
 * If a referenced componentId isn't deployed on the target — because
 * cohesion_sync wasn't run, or the component was renamed without
 * propagation — Cohesion silently renders nothing in that slot. The
 * apply itself succeeds. Operators don't notice until they browse
 * the page.
 *
 * This preflight catches the gap before apply by walking every
 * paragraph's / cohesion_layout's / component_content's json_values,
 * collecting the distinct componentId values, and checking each
 * against the target's installed `cohesion_component` config.
 *
 * Findings are `error` severity by default — missing components
 * mean broken rendering, which is a real apply-blocking concern.
 * Operator can fix by running `drush cohesion:import` (or whatever
 * cohesion_sync workflow they use) and retrying.
 */
final readonly class CohesionComponentPreflight implements ContentPreflightInterface {

  /**
   * Entity types whose payloads carry a `json_values` field.
   *
   * Only these need scanning — saves walking every entity in the
   * package looking for a key that isn't there.
   */
  private const ENTITY_TYPES_WITH_JSON_VALUES = [
    'cohesion_layout',
    'component_content',
  ];

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function check(PackageReaderInterface $reader): array {
    if (!$this->entityTypeManager->hasDefinition('cohesion_component')) {
      // Cohesion isn't installed on the target — the structural
      // preflight catches this via missing_module. No content
      // findings to add.
      return [];
    }

    $referencedIds = $this->collectReferencedComponentIds($reader);
    if ($referencedIds === []) {
      return [];
    }
    // Batch lookup: load all referenced ids, see which exist.
    $storage = $this->entityTypeManager->getStorage('cohesion_component');
    $found = array_keys($storage->loadMultiple(array_keys($referencedIds)));
    $missing = array_diff(array_keys($referencedIds), $found);
    if ($missing === []) {
      return [];
    }
    $findings = [];
    foreach ($missing as $componentId) {
      $count = $referencedIds[$componentId];
      $findings[] = [
        'code' => 'missing_cohesion_component',
        'message' => sprintf(
          'Component "%s" is referenced by %d component instance(s) in the package but is not deployed on the target. Run `drush cohesion:import` (or your cohesion_sync workflow) on the target before applying.',
          $componentId,
          $count,
        ),
        'severity' => 'error',
      ];
    }
    return $findings;
  }

  /**
   * Collects distinct componentId machine names with reference counts.
   *
   * Walks every package entity payload that carries json_values.
   *
   * @return array<string, int>
   *   Map keyed by componentId, value = reference count.
   */
  private function collectReferencedComponentIds(PackageReaderInterface $reader): array {
    $ids = [];
    foreach ($reader->iterateEntities() as $entry) {
      $payload = $entry['payload'];
      $entityType = (string) ($payload['entity_type'] ?? '');
      if (!in_array($entityType, self::ENTITY_TYPES_WITH_JSON_VALUES, TRUE)) {
        continue;
      }
      $jsonValues = $this->extractJsonValuesString($payload);
      if ($jsonValues === '') {
        continue;
      }
      // Use a regex sweep for componentId — significantly faster than
      // parsing the whole JSON for every entity. The shape is stable:
      // "componentId":"<machine-name>" (machine names are
      // [a-z][a-z0-9_]* in Cohesion).
      preg_match_all('/"componentId"\s*:\s*"([a-z][a-z0-9_]*)"/i', $jsonValues, $matches);
      foreach ($matches[1] as $componentId) {
        $ids[$componentId] = ($ids[$componentId] ?? 0) + 1;
      }
    }
    return $ids;
  }

  /**
   * Pulls the json_values string out of an entity's packaged payload.
   *
   * The serializer emits each field's items as an array; for the
   * json_values string_long field, the value is at
   * `fields.json_values.values[0].value`.
   */
  private function extractJsonValuesString(array $payload): string {
    $items = $payload['fields']['json_values']['values'] ?? NULL;
    if (!is_array($items) || $items === []) {
      return '';
    }
    $first = $items[0] ?? [];
    return is_array($first) ? (string) ($first['value'] ?? '') : '';
  }

}
