<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas\Preflight;

use Drupal\content_graph\Import\ContentPreflightInterface;
use Drupal\content_graph\Package\PackageReaderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Detects Canvas component-definition drift between source and target.
 *
 * Background:
 *
 * Canvas's `component_tree` field items reference a `component_id`
 * (e.g. `sdc.haven_theme.heading`) AND carry an `inputs` JSON blob
 * keyed by input-prop names declared by that Component config. The
 * Component config also tags each version with a `component_version`
 * (xxh64 hash of the active definition) which the item records.
 *
 * If someone edits the Component on the target — adds a prop, renames
 * a prop, removes a prop — the target's active version hash AND its
 * declared prop set diverge from what the content was authored
 * against. Apply succeeds (the JSON columns don't validate against
 * the live schema), but rendering goes sideways: missing props
 * silently fall back to defaults, renamed props show empty values.
 *
 * Two drift signals this preflight looks at:
 *
 * 1. **Unknown input prop names** — content references `media` but
 *    the target Component declares only `{heading, body}`. High-
 *    confidence drift: the prop literally does not exist on target.
 *
 * 2. **Component-version-hash mismatch** — content's items record a
 *    `component_version` from the source; if every item for a given
 *    component_id carries a hash the target doesn't recognize as
 *    its current `active` version, the definition has drifted (or
 *    the source was on an older version). Lower-confidence — version
 *    bumps may also happen via legitimate redeploy — so finding is
 *    a warning, not an error.
 *
 * Both drift signals are `warning` severity. Operators triage them by
 * deploying the source's Component config via `drush cdi` (or whatever
 * workflow handles config). Apply isn't blocked because the same
 * warning will repeat next deploy until the config catches up, and
 * operators may legitimately choose to apply now and fix config later.
 *
 * 3. **Component absent from the target** — an `error`, and the one
 *    signal that does block. This was originally skipped on the
 *    grounds that core's config validation would report it, which is
 *    not so: `component_id` lives in a JSON column that is never
 *    checked against live config, which is the same reason this class
 *    exists. Observed on a real cross-site plan, a page needing 40-odd
 *    `sdc.haven_theme.*` components planned clean against a target
 *    holding none of them, and would have applied and rendered empty.
 *    Unlike drift there is nothing to weigh: the component cannot
 *    render, and no later stage refuses on its behalf.
 */
final readonly class CanvasComponentVersionPreflight implements ContentPreflightInterface {

  /**
   * Cap on component ids named in the missing-component finding.
   *
   * A page carrying a whole theme's component set would otherwise bury
   * every other finding on the plan.
   */
  private const MISSING_REPORT_LIMIT = 15;

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function check(PackageReaderInterface $reader): array {
    if (!$this->entityTypeManager->hasDefinition('component')) {
      return [];
    }
    $observed = $this->collectComponentUsage($reader);
    if ($observed === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('component');
    $findings = [];
    $missing = [];

    foreach ($observed as $componentId => $usage) {
      $target = $storage->load($componentId);

      if ($target === NULL) {
        // Absent, not drifted. This used to be skipped on the grounds
        // that core's config validation would report it, but there is
        // no such validation to fall back on: component_id lives in a
        // JSON column that is never checked against live config, which
        // is the same reason this class exists at all. Unreported, the
        // apply succeeds and the page renders as nothing.
        $missing[] = $componentId;
        continue;
      }

      if (!method_exists($target, 'toArray')) {
        // Present but not inspectable, so drift cannot be judged. Not
        // the same as absent, and not worth reporting as a problem.
        continue;
      }

      $targetArr = $target->toArray();
      $targetProps = $this->extractTargetPropNames($targetArr);
      $targetVersion = $this->extractTargetActiveVersion($targetArr);

      if ($targetProps !== []) {
        $unknownProps = array_diff($usage['props'], $targetProps);
        if ($unknownProps !== []) {
          $findings[] = [
            'code' => 'canvas_component_unknown_props',
            'message' => sprintf(
              'Component "%s": content references input prop(s) [%s] that are not declared in the target\'s Component config. The component definition has drifted between source and target — re-deploy the source\'s component config and retry.',
              $componentId,
              implode(', ', $unknownProps),
            ),
            'severity' => 'warning',
          ];
        }
      }
      if ($targetVersion !== '' && $usage['versions'] !== [] && !in_array($targetVersion, $usage['versions'], TRUE)) {
        $findings[] = [
          'code' => 'canvas_component_version_drift',
          'message' => sprintf(
            'Component "%s": content was authored against version(s) [%s] but the target\'s active version is "%s". Rendering may differ if the definition changed materially between versions.',
            $componentId,
            implode(', ', $usage['versions']),
            $targetVersion,
          ),
          'severity' => 'warning',
        ];
      }
    }

    if ($missing !== []) {
      sort($missing);

      // An error, unlike the drift findings above. Drift is a judgement
      // call an operator may accept; a component that is simply not
      // there cannot render, and no later stage will refuse the apply
      // on its behalf. One finding rather than one per component: a
      // page carrying a whole theme's component set would otherwise
      // bury every other finding on the plan.
      $findings[] = [
        'code' => 'canvas_component_missing',
        'message' => sprintf(
          '%d Canvas component(s) used by this content do not exist on the target: %s. The pages will apply and render empty until the component config is deployed here.',
          count($missing),
          implode(', ', array_slice($missing, 0, self::MISSING_REPORT_LIMIT))
            . (count($missing) > self::MISSING_REPORT_LIMIT ? ', ...' : ''),
        ),
        'severity' => 'error',
      ];
    }

    return $findings;
  }

  /**
   * Groups input-prop names and component versions by component_id.
   *
   * Walks every canvas_page entity payload in the package.
   *
   * @return array<string, array{props: list<string>, versions: list<string>}>
   *   Observed usage keyed by component config id, each entry holding the
   *   input-prop names and component_version hashes seen across items.
   */
  private function collectComponentUsage(PackageReaderInterface $reader): array {
    $byComponent = [];
    foreach ($reader->iterateEntities() as $entry) {
      $payload = $entry['payload'];
      if ((string) ($payload['entity_type'] ?? '') !== 'canvas_page') {
        continue;
      }
      $items = $payload['fields']['components']['values'] ?? NULL;
      if (!is_array($items)) {
        continue;
      }
      foreach ($items as $item) {
        if (!is_array($item)) {
          continue;
        }
        $componentId = (string) ($item['component_id'] ?? '');
        if ($componentId === '') {
          continue;
        }
        $byComponent[$componentId] ??= ['props' => [], 'versions' => []];

        $version = (string) ($item['component_version'] ?? '');
        if ($version !== '' && !in_array($version, $byComponent[$componentId]['versions'], TRUE)) {
          $byComponent[$componentId]['versions'][] = $version;
        }

        $propNames = $this->extractInputPropNames($item['inputs'] ?? NULL);
        foreach ($propNames as $name) {
          if (!in_array($name, $byComponent[$componentId]['props'], TRUE)) {
            $byComponent[$componentId]['props'][] = $name;
          }
        }
      }
    }
    return $byComponent;
  }

  /**
   * Decodes one `inputs` value and returns its top-level prop names.
   *
   * @return list<string>
   *   The top-level prop names declared in the inputs.
   */
  private function extractInputPropNames(mixed $inputs): array {
    if (is_string($inputs) && $inputs !== '') {
      $decoded = json_decode($inputs, TRUE);
      $inputs = is_array($decoded) ? $decoded : NULL;
    }
    if (!is_array($inputs)) {
      return [];
    }
    return array_values(array_filter(
      array_keys($inputs),
      static fn ($k): bool => is_string($k) && $k !== '',
    ));
  }

  /**
   * Pulls the declared input-prop names out of a Component config.
   *
   * Canvas stores active prop definitions at
   * `versioned_properties.active.settings.prop_field_definitions`,
   * same path the SchemaReader uses. We just collect the keys here.
   *
   * @return list<string>
   *   The input-prop names declared by the target Component config.
   */
  private function extractTargetPropNames(array $componentArr): array {
    $props = $componentArr['versioned_properties']['active']['settings']['prop_field_definitions'] ?? NULL;
    if (!is_array($props)) {
      return [];
    }
    return array_values(array_filter(
      array_keys($props),
      static fn ($k): bool => is_string($k) && $k !== '',
    ));
  }

  /**
   * Returns the target Component config's active-version hash if recorded.
   *
   * Canvas writes the active version's xxh64 id at
   * `versioned_properties.active.id` (also surfaced as
   * `versioned_properties.active.version` in some releases). We try
   * both keys and return whichever is set; empty string means we
   * couldn't determine the target's version, so version-drift
   * comparison is skipped.
   */
  private function extractTargetActiveVersion(array $componentArr): string {
    $active = $componentArr['versioned_properties']['active'] ?? NULL;
    if (!is_array($active)) {
      return '';
    }
    foreach (['id', 'version', 'hash'] as $key) {
      $candidate = $active[$key] ?? NULL;
      if (is_string($candidate) && $candidate !== '') {
        return $candidate;
      }
    }
    return '';
  }

}
