<?php

declare(strict_types=1);

namespace Drupal\content_graph_site_studio\Preflight;

use Drupal\content_graph\Import\ContentPreflightInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Surfaces field-UUID drift against the target's component config.
 *
 * Compares field UUIDs referenced by source content against the
 * target's cohesion_component config.
 *
 * Background:
 *
 * A Cohesion component's form fields each carry an internal UUID
 * assigned when the component is created in the UI. Those UUIDs
 * appear in two places:
 *
 * 1. The component config's own json_values (its form definition)
 * 2. The content's json_values, inside `model[<instance_uuid>]`
 *    where each KEY is a field UUID that refers back to the
 *    component's form
 *
 * When cohesion_sync deploys the component config across sites,
 * the field UUIDs travel along. **If someone instead re-creates
 * the component directly on the target (same machine name, fresh
 * field UUIDs), content references UUIDs that don't bind on
 * target — layout renders structurally but every field is blank.**
 *
 * This preflight catches the common case via a heuristic: extract
 * every UUID-shaped string from the target's component config,
 * compare against the field UUIDs the content references. Content
 * UUIDs not in the target's set are suspect.
 *
 * Limitations:
 *
 * - **False negatives possible**: the comparison set includes
 *   non-field UUIDs from the component's config (instance UUIDs,
 *   dropzone UUIDs from any pre-staged config), so a drifted UUID
 *   might coincidentally match. The check catches the common case
 *   (fully re-created component → entirely different UUIDs) but
 *   not edge cases.
 * - **False positives are rare** but possible if a content field
 *   UUID happens to match a non-field UUID in the target's config.
 * - **Findings are `warning`-severity** for both reasons above:
 *   apply isn't blocked, just flagged for operator triage.
 *
 * For high-confidence detection an operator should compare the
 * source's and target's component configs directly via cohesion's
 * own diff tooling. This preflight is the cheap automated signal.
 */
final readonly class CohesionFieldUuidDriftPreflight implements ContentPreflightInterface {

  /**
   * Entity types whose json_values payloads must be scanned.
   */
  private const ENTITY_TYPES_WITH_JSON_VALUES = [
    'cohesion_layout',
    'component_content',
  ];

  /**
   * Canonical 36-char hyphenated UUID pattern.
   *
   * Cohesion stores UUIDs in canonical form throughout content.
   * The 32-char compact form sometimes appears in older imports
   * but is normalized at content_graph's entry points.
   */
  private const UUID_PATTERN = '/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/i';

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function check(PackageReaderInterface $reader): array {
    if (!$this->entityTypeManager->hasDefinition('cohesion_component')) {
      return [];
    }
    // Build a map: componentId → set of content-side field UUIDs in use.
    $contentFieldsByComponent = $this->collectContentFieldUuidsByComponent($reader);
    if ($contentFieldsByComponent === []) {
      return [];
    }
    // For each referenced componentId, extract target's UUID set and
    // diff. Skip components that aren't on target (the componentId
    // preflight catches those as a separate error).
    $storage = $this->entityTypeManager->getStorage('cohesion_component');
    $findings = [];
    foreach ($contentFieldsByComponent as $componentId => $contentUuids) {
      $target = $storage->load($componentId);
      if ($target === NULL) {
        // CohesionComponentPreflight emits a missing_cohesion_component
        // finding for this case; we don't pile on with a drift warning
        // on a component that doesn't exist yet.
        continue;
      }
      $targetUuids = $this->extractAllUuidsFromConfig($target);
      $drifted = array_diff(array_keys($contentUuids), $targetUuids);
      if ($drifted === []) {
        continue;
      }
      $findings[] = [
        'code' => 'cohesion_field_uuid_drift',
        'message' => sprintf(
          'Component "%s" appears to have been re-created or modified on the target: %d field UUID(s) referenced in content are not present in the target\'s component config. Rendering will likely show empty fields. Re-deploy the component via cohesion_sync from source.',
          $componentId,
          count($drifted),
        ),
        'severity' => 'warning',
      ];
    }
    return $findings;
  }

  /**
   * Collects content-side field UUIDs keyed by componentId.
   *
   * Walks package entities, collecting field UUIDs referenced in each
   * component instance's model, keyed by the instance's componentId.
   *
   * @return array<string, array<string, true>>
   *   Map: componentId to set of field UUIDs (as keys).
   */
  private function collectContentFieldUuidsByComponent(PackageReaderInterface $reader): array {
    $out = [];
    foreach ($reader->iterateEntities() as $entry) {
      $payload = $entry['payload'];
      $entityType = (string) ($payload['entity_type'] ?? '');
      if (!in_array($entityType, self::ENTITY_TYPES_WITH_JSON_VALUES, TRUE)) {
        continue;
      }
      $jsonString = $this->extractJsonValuesString($payload);
      if ($jsonString === '') {
        continue;
      }
      $decoded = json_decode($jsonString, TRUE);
      if (!is_array($decoded)) {
        continue;
      }
      $canvas = $decoded['canvas'] ?? [];
      $model = $decoded['model'] ?? [];
      if (!is_array($canvas) || !is_array($model)) {
        continue;
      }
      // Map instance UUID → componentId by walking the canvas tree.
      $instanceComponentMap = [];
      $this->mapInstancesToComponents($canvas, $instanceComponentMap);
      foreach ($model as $instanceUuid => $fields) {
        if (!is_string($instanceUuid) || !is_array($fields)) {
          continue;
        }
        $componentId = $instanceComponentMap[$instanceUuid] ?? NULL;
        if ($componentId === NULL) {
          continue;
        }
        foreach (array_keys($fields) as $fieldKey) {
          // Field UUIDs are UUID-shaped strings; other keys in model
          // (e.g. "settings") are not. Filter for UUID-shape.
          if (is_string($fieldKey) && preg_match(self::UUID_PATTERN, $fieldKey) === 1) {
            $out[$componentId][$fieldKey] = TRUE;
          }
        }
      }
    }
    return $out;
  }

  /**
   * Maps instance UUIDs to their componentIds.
   *
   * Recursively walks the canvas tree.
   *
   * @param list<array<string, mixed>> $nodes
   *   Canvas-tree nodes at the current depth.
   * @param array<string, string> $map
   *   Mutable map: instance uuid → componentId.
   */
  private function mapInstancesToComponents(array $nodes, array &$map): void {
    foreach ($nodes as $node) {
      if (!is_array($node)) {
        continue;
      }
      if (isset($node['uuid'], $node['componentId']) && is_string($node['uuid']) && is_string($node['componentId'])) {
        $map[$node['uuid']] = $node['componentId'];
      }
      if (isset($node['children']) && is_array($node['children'])) {
        $this->mapInstancesToComponents($node['children'], $map);
      }
    }
  }

  /**
   * Returns the set of UUID-shaped strings in a Component config.
   *
   * Includes instance UUIDs, dropzone UUIDs, AND field UUIDs — the
   * field UUIDs are the ones we care about, but they're mixed
   * together with the others in the component's json_values. False
   * negatives in drift detection are possible (a drifted field UUID
   * could coincidentally match a non-field UUID in the target's
   * config); the preflight finding's `warning` severity acknowledges
   * this.
   *
   * @return list<string>
   *   Lowercased, de-duplicated UUID strings found in the config.
   */
  private function extractAllUuidsFromConfig(object $componentConfig): array {
    if (!method_exists($componentConfig, 'toArray')) {
      return [];
    }
    $haystack = json_encode($componentConfig->toArray());
    if ($haystack === FALSE) {
      return [];
    }
    preg_match_all(self::UUID_PATTERN, $haystack, $matches);
    return array_values(array_unique(array_map('strtolower', $matches[0])));
  }

  /**
   * Pulls the json_values string out of an entity's packaged payload.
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
