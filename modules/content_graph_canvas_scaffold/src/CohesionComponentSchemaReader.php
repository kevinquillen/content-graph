<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Default reader — parses json_values and walks componentForm + canvas trees.
 *
 * Two passes:
 *
 * 1. Walk `componentForm` recursively. Container types
 *    (`form-section`, `form-tab-container`, `form-tab-item`,
 *    `form-accordion`) are traversed for their children but
 *    emit nothing themselves. `form-helptext` is dropped (purely
 *    informational). Every other `type: form-field` becomes a
 *    `NormalizedField`, pulling its concrete settings from
 *    `model[<uuid>].settings`.
 *
 * 2. Walk `canvas` recursively. Nodes with
 *    `uid="component-drop-zone-placeholder"` become
 *    `NormalizedSlot`s, with the slot machine name sanitized from
 *    the dropzone title (or `content` for the single-dropzone
 *    case).
 *
 * Stateless; safe to share as a singleton service.
 */
final readonly class CohesionComponentSchemaReader implements CohesionComponentSchemaReaderInterface {

  /**
   * Form-element UIDs we traverse for their children but emit no prop for.
   */
  private const array CONTAINER_UIDS = [
    'form-section',
    'form-tab-container',
    'form-tab-item',
    'form-accordion',
    'form-fieldset',
  ];

  /**
   * Form-element UIDs we drop entirely (no prop, no traversal).
   */
  private const array SKIP_UIDS = [
    'form-helptext',
    'form-help',
  ];

  /**
   * UID identifying a dropzone in the canvas tree.
   */
  private const string DROPZONE_UID = 'component-drop-zone-placeholder';

  public function read(string $cohesionComponentId, string $label, string $cohesionUuid, string $jsonValues, string $stripPrefix = 'cpt_'): NormalizedComponent {
    $decoded = $jsonValues !== '' ? json_decode($jsonValues, TRUE) : NULL;
    if (!is_array($decoded)) {
      $decoded = [];
    }

    $componentForm = is_array($decoded['componentForm'] ?? NULL) ? $decoded['componentForm'] : [];
    $model = is_array($decoded['model'] ?? NULL) ? $decoded['model'] : [];
    $canvas = is_array($decoded['canvas'] ?? NULL) ? $decoded['canvas'] : [];

    $fields = [];
    foreach ($componentForm as $node) {
      if (is_array($node)) {
        $this->walkFormTree($node, $model, $fields);
      }
    }

    $dropzones = [];
    foreach ($canvas as $node) {
      if (is_array($node)) {
        $this->collectDropzones($node, $dropzones);
      }
    }
    $slots = $this->dropzonesToSlots($dropzones);

    // Empty-component handling. Cohesion components with no
    // form-fields and no dropzones almost always wrap
    // componentContent (Cohesion's reusable component-instance
    // entity) and internally render other component refs.
    // Examples seen on real customer sites: cpt_contact_form
    // wrapping cpt_webform without exposing any editor controls.
    //
    // Canvas equivalent: a component that accepts a Canvas
    // Pattern or component-tree fragment in a slot. Inject a
    // default `content` slot so the resulting SDC/Code Component
    // is at least addressable in the editor — operator drops
    // patterns or migrated canvas_page fragments into that slot.
    $componentLevelNotes = [];
    if ($fields === [] && $slots === []) {
      $hasCompositeRefs = $this->canvasContainsComponentRefs($canvas);
      $slots[] = new NormalizedSlot(
        cohesionDropzoneUuid: '_synthetic_content_slot',
        machineName: 'content',
        title: 'Content',
      );
      $componentLevelNotes[] = $hasCompositeRefs
        ? 'Component had no form fields or dropzones but its canvas tree references other Cohesion components — likely a wrapper around componentContent. Default `content` slot injected so the Canvas component is addressable; operator places matching Canvas Patterns or migrated canvas_page fragments into that slot.'
        : 'Component had no form fields and no dropzones. Default `content` slot injected so the Canvas component is at least usable; consider whether this component is needed at all in the destination.';
    }

    return new NormalizedComponent(
      cohesionComponentId: $cohesionComponentId,
      cohesionUuid: $cohesionUuid,
      label: $label,
      targetMachineName: $this->sanitizeComponentName($cohesionComponentId, $stripPrefix),
      fields: $fields,
      slots: $slots,
      componentLevelNotes: $componentLevelNotes,
    );
  }

  /**
   * Walks the canvas tree looking for any `componentId` references
   * (instances of OTHER Cohesion components). Excludes dropzones,
   * which are placeholders rather than component references.
   *
   * @param list<array<string, mixed>> $canvas
   */
  private function canvasContainsComponentRefs(array $canvas): bool {
    $stack = $canvas;
    while ($stack !== []) {
      $node = array_pop($stack);
      if (!is_array($node)) {
        continue;
      }
      $uid = (string) ($node['uid'] ?? '');
      $componentId = (string) ($node['componentId'] ?? '');
      if ($componentId !== '' && $uid !== self::DROPZONE_UID) {
        return TRUE;
      }
      $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
      foreach ($children as $child) {
        $stack[] = $child;
      }
    }
    return FALSE;
  }

  /**
   * Sanitizes a Cohesion component id into a Canvas-side machine name.
   *
   * Strips the configured prefix (`cpt_` by default) so the destination
   * codebase doesn't carry Cohesion-isms in file names, SDC ids, JSX
   * class names, or config entity machine names. Stripping is skipped
   * when the result would be empty or start with a non-letter character
   * — preserves the original id in edge cases like `cpt_50_50_container`
   * where the stripped form would start with a digit.
   *
   * Slot names (from dropzone titles) and field machine names (operator-
   * defined per cohesion_component) are NOT touched here — those go
   * through `sanitizeMachineName()` and don't typically carry `cpt_`.
   */
  private function sanitizeComponentName(string $cohesionId, string $stripPrefix): string {
    $lower = strtolower($cohesionId);
    if ($stripPrefix !== '' && str_starts_with($lower, $stripPrefix)) {
      $candidate = substr($lower, strlen($stripPrefix));
      if ($candidate !== '' && preg_match('/^[a-z]/', $candidate)) {
        $lower = $candidate;
      }
    }
    return $this->sanitizeMachineName($lower);
  }

  /**
   * @param array<string, mixed> $node
   * @param array<string, array<string, mixed>> $model
   * @param list<NormalizedField> $fields
   */
  private function walkFormTree(array $node, array $model, array &$fields): void {
    $uid = (string) ($node['uid'] ?? '');
    $type = (string) ($node['type'] ?? '');

    if (in_array($uid, self::SKIP_UIDS, TRUE)) {
      return;
    }

    if ($type === 'form-field' && !in_array($uid, self::CONTAINER_UIDS, TRUE)) {
      $field = $this->buildField($node, $model);
      if ($field !== NULL) {
        $fields[] = $field;
      }
      return;
    }

    // Container or unknown wrapper — recurse into children.
    $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
    foreach ($children as $child) {
      if (is_array($child)) {
        $this->walkFormTree($child, $model, $fields);
      }
    }
  }

  /**
   * @param array<string, mixed> $node
   * @param array<string, array<string, mixed>> $model
   */
  private function buildField(array $node, array $model): ?NormalizedField {
    $uuid = (string) ($node['uuid'] ?? '');
    if ($uuid === '') {
      return NULL;
    }

    $formFieldUid = (string) ($node['uid'] ?? '');
    $title = (string) ($node['title'] ?? $formFieldUid);
    $translate = !empty($node['translate']);

    $modelEntry = is_array($model[$uuid] ?? NULL) ? $model[$uuid] : [];
    $settings = is_array($modelEntry['settings'] ?? NULL) ? $modelEntry['settings'] : [];

    $machineNameRaw = is_string($settings['machineName'] ?? NULL) ? (string) $settings['machineName'] : '';
    $requiresReview = $machineNameRaw === '';
    $machineName = $machineNameRaw !== ''
      ? $machineNameRaw
      : 'field_' . substr($uuid, 0, 8);

    $modelType = is_string($settings['type'] ?? NULL) ? (string) $settings['type'] : NULL;
    $required = !empty($settings['required']);
    $default = $modelEntry['model']['value'] ?? NULL;

    return new NormalizedField(
      cohesionFieldUuid: $uuid,
      machineName: $machineName,
      title: $title,
      formFieldUid: $formFieldUid,
      modelType: $modelType,
      settings: $settings,
      required: $required,
      translate: $translate,
      defaultValue: $default,
      requiresReview: $requiresReview,
    );
  }

  /**
   * @param array<string, mixed> $node
   * @param list<array{uuid: string, title: string}> $dropzones
   */
  private function collectDropzones(array $node, array &$dropzones): void {
    $uid = (string) ($node['uid'] ?? '');
    if ($uid === self::DROPZONE_UID) {
      $dropzones[] = [
        'uuid' => (string) ($node['uuid'] ?? ''),
        'title' => (string) ($node['title'] ?? 'Content'),
      ];
      // Dropzones may carry children in component definitions
      // (rare), but they're irrelevant for scaffolding the
      // *target* slot definition. Stop walking here.
      return;
    }
    $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
    foreach ($children as $child) {
      if (is_array($child)) {
        $this->collectDropzones($child, $dropzones);
      }
    }
  }

  /**
   * Translates a list of raw dropzone records into NormalizedSlots.
   *
   * Naming:
   * - Single dropzone with no specific title: `content`.
   * - Multiple dropzones: sanitized title; collision fallback adds
   *   numeric suffix.
   *
   * @param list<array{uuid: string, title: string}> $dropzones
   *
   * @return list<NormalizedSlot>
   */
  private function dropzonesToSlots(array $dropzones): array {
    if ($dropzones === []) {
      return [];
    }
    if (count($dropzones) === 1) {
      return [new NormalizedSlot(
        cohesionDropzoneUuid: $dropzones[0]['uuid'],
        machineName: 'content',
        title: $dropzones[0]['title'] ?: 'Content',
      )];
    }
    $used = [];
    $slots = [];
    foreach ($dropzones as $index => $dz) {
      $base = $this->sanitizeMachineName($dz['title']);
      if ($base === '' || $base === 'component_drop_zone') {
        $base = 'slot_' . ($index + 1);
      }
      $name = $base;
      $i = 1;
      while (isset($used[$name])) {
        $i++;
        $name = $base . '_' . $i;
      }
      $used[$name] = TRUE;
      $slots[] = new NormalizedSlot(
        cohesionDropzoneUuid: $dz['uuid'],
        machineName: $name,
        title: $dz['title'] ?: ucfirst(str_replace('_', ' ', $name)),
      );
    }
    return $slots;
  }

  /**
   * Sanitizes a human label to a snake_case machine name.
   */
  private function sanitizeMachineName(string $raw): string {
    $lower = strtolower($raw);
    $underscored = preg_replace('/[^a-z0-9]+/', '_', $lower) ?? '';
    return trim($underscored, '_');
  }

}
