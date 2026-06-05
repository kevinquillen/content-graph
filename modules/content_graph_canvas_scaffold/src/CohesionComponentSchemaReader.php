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

  /**
   * Cohesion's known built-in canvas-side render-element UIDs.
   *
   * Anything in the canvas tree whose `uid` is NOT in this set
   * (and isn't a dropzone or a component instance) is treated as
   * a custom Cohesion render element — almost certainly customer-
   * owned PHP plugin code on the source site that the destination
   * has no equivalent for without manual porting.
   *
   * Kept conservative on purpose: false-positives (declaring a
   * real built-in as "custom") only over-report dependencies,
   * which is recoverable. False-negatives (missing a real custom
   * element) silently fail to surface the porting work, which
   * isn't.
   */
  private const array BUILTIN_UIDS = [
    // Layout primitives
    'container', 'row-for-columns', 'column',
    // Content primitives
    'button', 'image', 'link', 'paragraph', 'heading', 'text',
    'inline-element', 'html-element',
    // Component-tree structural
    'component', self::DROPZONE_UID,
  ];

  /**
   * Drupal-integration UIDs — built into Cohesion but wrap a Drupal
   * core/contrib concept (block plugin, menu, breadcrumb). These
   * surface as transport dependencies (operator needs the underlying
   * Drupal entity on the destination).
   */
  private const array DRUPAL_INTEGRATION_UIDS = [
    'drupal-block', 'drupal-menu', 'breadcrumb',
  ];

  /**
   * View-element UIDs. Each one typically renders a Drupal View.
   * Surfaced as a transport dependency.
   */
  private const array VIEW_ELEMENT_UIDS = [
    'site_studio_views_element',
  ];

  public function read(string $cohesionComponentId, string $label, string $cohesionUuid, string $jsonValues, string $stripPrefix = 'cpt_', string $cohesionCategoryId = ''): NormalizedComponent {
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

    // Analyze the canvas tree for external references (Drupal blocks,
    // composite Cohesion refs, View elements, custom render elements).
    // Used both for per-component review notes (empty-component case)
    // and for the cross-component DEPENDENCIES.md.
    $dependencies = $this->analyzeCanvasDependencies($canvas, $model);

    // Empty-component handling. Inject a default `content` slot when
    // the component would otherwise be unusable, and emit a category-
    // specific review note based on what the canvas tree contained.
    $componentLevelNotes = [];
    if ($fields === [] && $slots === []) {
      $slots[] = new NormalizedSlot(
        cohesionDropzoneUuid: '_synthetic_content_slot',
        machineName: 'content',
        title: 'Content',
      );
      $componentLevelNotes[] = $this->emptyComponentNote($dependencies);
    }

    return new NormalizedComponent(
      cohesionComponentId: $cohesionComponentId,
      cohesionUuid: $cohesionUuid,
      label: $label,
      targetMachineName: $this->sanitizeComponentName($cohesionComponentId, $stripPrefix),
      fields: $fields,
      slots: $slots,
      componentLevelNotes: $componentLevelNotes,
      canvasDependencies: $dependencies,
      cohesionCategoryId: $cohesionCategoryId,
    );
  }

  /**
   * Walks the canvas tree once, categorizing every node by what kind
   * of external transport dependency (if any) it represents.
   *
   * @param list<array<string, mixed>> $canvas
   * @param array<string, array<string, mixed>> $model
   */
  private function analyzeCanvasDependencies(array $canvas, array $model): CanvasDependencies {
    $drupalBlocks = [];
    $componentRefs = [];
    $viewElements = [];
    $customElements = [];
    $sawNonPrimitive = FALSE;

    $stack = $canvas;
    while ($stack !== []) {
      $node = array_pop($stack);
      if (!is_array($node)) {
        continue;
      }
      $uid = (string) ($node['uid'] ?? '');
      $componentId = (string) ($node['componentId'] ?? '');

      if ($componentId !== '' && $uid !== self::DROPZONE_UID) {
        $componentRefs[$componentId] = TRUE;
        $sawNonPrimitive = TRUE;
      }
      elseif ($uid === 'drupal-block') {
        $blockUuid = (string) ($node['uuid'] ?? '');
        $blockPluginId = $this->extractDrupalBlockPluginId($blockUuid, $model);
        if ($blockPluginId !== '') {
          $drupalBlocks[$blockPluginId] = TRUE;
        }
        $sawNonPrimitive = TRUE;
      }
      elseif (in_array($uid, self::VIEW_ELEMENT_UIDS, TRUE)) {
        $viewElements[$uid] = TRUE;
        $sawNonPrimitive = TRUE;
      }
      elseif (
        $uid !== ''
        && !in_array($uid, self::BUILTIN_UIDS, TRUE)
        && !in_array($uid, self::DRUPAL_INTEGRATION_UIDS, TRUE)
      ) {
        $customElements[$uid] = TRUE;
        $sawNonPrimitive = TRUE;
      }

      $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
      foreach ($children as $child) {
        $stack[] = $child;
      }
    }

    return new CanvasDependencies(
      drupalBlockPluginIds: array_keys($drupalBlocks),
      cohesionComponentRefs: array_keys($componentRefs),
      viewElementUids: array_keys($viewElements),
      customRenderElementUids: array_keys($customElements),
      hasOnlyPrimitives: !$sawNonPrimitive,
    );
  }

  /**
   * Pulls a Drupal block plugin id (e.g. `customtestblock`) out of
   * the model dict for a given `drupal-block` element's uuid.
   *
   * @param array<string, array<string, mixed>> $model
   */
  private function extractDrupalBlockPluginId(string $blockUuid, array $model): string {
    if ($blockUuid === '' || !isset($model[$blockUuid]) || !is_array($model[$blockUuid])) {
      return '';
    }
    $settings = is_array($model[$blockUuid]['settings'] ?? NULL) ? $model[$blockUuid]['settings'] : [];
    return is_string($settings['block'] ?? NULL) ? (string) $settings['block'] : '';
  }

  /**
   * Returns the right review-note text for an empty component based
   * on what its canvas tree contained.
   */
  private function emptyComponentNote(CanvasDependencies $deps): string {
    if ($deps->drupalBlockPluginIds !== []) {
      return sprintf(
        'Empty Cohesion component that wraps Drupal block(s): %s. Canvas auto-generates `canvas.component.block.<id>` for any registered Drupal block, so the operator can use Canvas\'s built-in block component on the destination instead of relying on this SDC. Default `content` slot was injected for completeness; safe to remove if the operator uses the block component directly.',
        implode(', ', $deps->drupalBlockPluginIds),
      );
    }
    if ($deps->viewElementUids !== []) {
      return 'Empty Cohesion component that wraps a View element. Canvas exposes Views through its standard integration — consider using a Canvas Code Component with `dataDependencies` pointing at the View, or expose the View as a block. Default `content` slot was injected as a placeholder; rework based on which approach the operator chooses.';
    }
    if ($deps->customRenderElementUids !== []) {
      return sprintf(
        'Empty Cohesion component that uses custom Cohesion render element(s) `%s`. These are NOT exportable Drupal config — they\'re customer-owned PHP plugin code in the source Cohesion module. Destination requires a manual port of the equivalent functionality (as a Canvas SDC, Code Component, or block plugin). Default `content` slot was injected as a fallback.',
        implode(', ', $deps->customRenderElementUids),
      );
    }
    if ($deps->cohesionComponentRefs !== []) {
      return sprintf(
        'Empty Cohesion component referencing other Cohesion components (%s) — likely a pre-baked layout / pattern (Cohesion\'s componentContent equivalent at the config level). **Consider authoring this as a Canvas Pattern (`canvas.pattern.*` config entity)** rather than as an SDC: Patterns are reusable component_tree fragments and match this concept better than a single-component SDC. Default `content` slot was injected as a fallback so the scaffold is at least usable.',
        implode(', ', array_slice($deps->cohesionComponentRefs, 0, 4)),
      );
    }
    return 'Empty Cohesion component using only built-in Cohesion render primitives. Likely a pure-styling decoration element. Consider whether this needs to exist as a Canvas component at all — a CSS class on existing elements may achieve the same result. Default `content` slot was injected as a fallback.';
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
  /**
   * Sanitizes an arbitrary string into a Canvas-valid machine name.
   *
   * Strips non-alphanumeric to underscores, lowercases, trims edge
   * underscores. The result must satisfy Canvas's machineName
   * constraint (`/^[a-z]([a-zA-Z0-9_-]*[a-zA-Z0-9])*$/`) which
   * requires a leading lowercase letter — for digit-leading or
   * empty inputs (e.g. a Cohesion component literally named
   * "50/50"), prepends `cg_` via `NormalizedField::prefixIfNeeded()`.
   * Without that prefix:
   *
   *  - `machineName` validation fails on import.
   *  - The JSX `const ${ComponentName} = ...` may also fail
   *    (jsxComponentName() does Pascal-case from snake_case parts).
   *  - The generated filename `canvas.js_component.50_50.yml` is a
   *    valid Drupal config name, but the component inside cannot
   *    load.
   */
  private function sanitizeMachineName(string $raw): string {
    $lower = strtolower($raw);
    $underscored = preg_replace('/[^a-z0-9]+/', '_', $lower) ?? '';
    $trimmed = trim($underscored, '_');
    return NormalizedField::prefixIfNeeded($trimmed);
  }

}
