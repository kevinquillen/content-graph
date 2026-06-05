<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

use Symfony\Component\Yaml\Yaml;

/**
 * Emits an SDC component scaffold: .component.yml + .twig.
 *
 * Schema structure follows JSON Schema / SDC conventions exactly:
 *
 * - `props.required` is a top-level sequence; per-prop `required:
 *   true` is never emitted.
 * - Every prop has an `examples` array, so Canvas validation passes
 *   for required props.
 * - Object props (image, link) get concrete `properties` shapes
 *   with type-correct examples, never bare `type: object`.
 * - Twig renders all slots via `{{ slot_name }}` — the SDC consumer
 *   convention, not `{% block %}` (template inheritance).
 *
 * Twig output stays barebones per ADR-0005 — single `<div>`
 * wrapper, one inner `<div>` per prop, one inner `<div>` per slot
 * with the slot variable. The themer rewrites with real markup.
 *
 * Review notes from the translator surface up to the drush command
 * (via ScaffoldEmissionResult.reviewNotes) and land in a separate
 * REVIEW_NOTES.md at the output directory root — never in the
 * emitted schema.
 */
final readonly class SdcScaffoldEmitter implements ScaffoldEmitterInterface {

  public function __construct(
    private PropTranslatorInterface $translator,
  ) {
  }

  public function emit(NormalizedComponent $component, string $outputDir): ScaffoldEmissionResult {
    $name = $component->targetMachineName;
    $dir = $outputDir . '/components/' . $name;
    if (!is_dir($dir) && !mkdir($dir, 0775, TRUE) && !is_dir($dir)) {
      throw new \RuntimeException(sprintf('Could not create directory: %s', $dir));
    }

    $schemaPath = $dir . '/' . $name . '.component.yml';
    $twigPath = $dir . '/' . $name . '.twig';

    [$schemaYaml, $notes] = $this->buildSchemaYaml($component);
    file_put_contents($schemaPath, $schemaYaml);
    file_put_contents($twigPath, $this->buildTwig($component));

    return new ScaffoldEmissionResult(
      filesWritten: [
        'components/' . $name . '/' . $name . '.component.yml',
        'components/' . $name . '/' . $name . '.twig',
      ],
      reviewNotes: $notes,
    );
  }

  /**
   * @return array{0: string, 1: list<string>}
   */
  private function buildSchemaYaml(NormalizedComponent $component): array {
    $properties = [];
    $required = [];
    $notes = [];

    foreach ($component->fields as $field) {
      $propName = $field->sanitizedPropName();
      $translation = $this->translator->translate($field, PropTranslatorInterface::TARGET_SDC);
      $properties[$propName] = $translation->schema;
      if ($field->required) {
        $required[] = $propName;
      }
      if ($translation->reviewNote !== NULL) {
        $notes[] = $translation->reviewNote;
      }
    }
    // Component-level notes (e.g. "this component was empty, default
    // content slot injected") prefix the per-prop notes so the
    // operator sees the overall situation first.
    $notes = [...$component->componentLevelNotes, ...$notes];

    // `$schema` URL matches the convention Mercury and other
    // Canvas-shipping SDC components use. Drupal core's SDC reader
    // validates against it; Canvas reuses it for component
    // discovery.
    //
    // `group:` and `description:` follow the patterns observed
    // across Mercury / Haven / Byte / canvas_test_sdc: `group:`
    // organizes the Canvas component picker (Base, Layout, Card,
    // etc.) and `description:` shows up in the editor's component
    // help text. Both are derived from the source Cohesion data.
    $schema = [
      '$schema' => 'https://git.drupalcode.org/project/drupal/-/raw/HEAD/core/assets/schemas/v1/metadata.schema.json',
      'name' => $component->label,
      'description' => sprintf('%s — migrated from Site Studio component `%s`.', $component->label, $component->cohesionComponentId),
      'status' => 'experimental',
    ];
    $group = $this->categoryToGroup($component->cohesionCategoryId);
    if ($group !== NULL) {
      $schema['group'] = $group;
    }
    $schema['props'] = [
      'type' => 'object',
      'properties' => $properties,
    ];
    if ($required !== []) {
      $schema['props']['required'] = $required;
    }
    // SDC spec requires `additionalProperties: false` when
    // properties is empty (per Drupal.org annotated docs). Doesn't
    // hurt for non-empty either — keeps schema validation strict.
    if ($properties === []) {
      $schema['props']['additionalProperties'] = FALSE;
    }
    if ($component->slots !== []) {
      $schema['slots'] = [];
      foreach ($component->slots as $slot) {
        $schema['slots'][$slot->machineName] = ['title' => $slot->title];
      }
    }

    return [
      $this->banner($component) . Yaml::dump($schema, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK),
      $notes,
    ];
  }

  /**
   * Renders the barebones Twig template:
   * outer `<div>` + one `<div>` per prop + one `<div>` per slot.
   *
   * Slot variables use the `{{ slot_name }}` convention (SDC consumer
   * slots), not `{% block %}` (template inheritance).
   *
   * Twig auto-escapes string variables by default; HTML-bearing props
   * (form-wysiwyg → `contentMediaType: text/html`) emit the `|raw`
   * filter so the rich content actually renders. Without it the
   * WYSIWYG markup appears as escaped literal text in the page —
   * same "no output" symptom as JSX without `<FormattedText>`.
   */
  private function buildTwig(NormalizedComponent $component): string {
    $lines = ['{#'];
    $lines[] = sprintf('  Generated from Cohesion component "%s" (id: %s).', $component->label, $component->cohesionComponentId);
    $lines[] = '  Barebones scaffold — themer rewrites with real markup.';
    $lines[] = '  See REVIEW_NOTES.md at the output directory root for context.';
    $lines[] = '#}';
    $lines[] = '<div>';
    foreach ($component->fields as $field) {
      $propName = $field->sanitizedPropName();
      $filter = $field->formFieldUid === 'form-wysiwyg' ? '|raw' : '';
      $lines[] = sprintf('  <div>{{ %s%s }}</div>', $propName, $filter);
    }
    foreach ($component->slots as $slot) {
      $lines[] = sprintf('  <div>{{ %s }}</div>', $slot->machineName);
    }
    $lines[] = '</div>';
    return implode("\n", $lines) . "\n";
  }

  private function banner(NormalizedComponent $component): string {
    return sprintf(
      "# Generated by drush canvas-scaffold:component from Cohesion component\n" .
      "# id: %s\n" .
      "# uuid: %s\n\n",
      $component->cohesionComponentId,
      $component->cohesionUuid,
    );
  }

  /**
   * Sanitizes a Cohesion category id (e.g. `cpt_cat_content`,
   * `cpt_cat_secondary_navigation`) into a Title Case SDC
   * `group:` label. Matches conventions observed in real
   * Canvas-shipping themes (Base, Layout, Card, Hero, Navigation).
   *
   * Returns NULL when no category is set or the value sanitizes
   * to empty — emitter omits the `group:` key entirely in that
   * case (preferable to emitting an empty string).
   */
  private function categoryToGroup(string $categoryId): ?string {
    if ($categoryId === '') {
      return NULL;
    }
    $lower = strtolower($categoryId);
    foreach (['cpt_cat_', 'cpt_category_'] as $prefix) {
      if (str_starts_with($lower, $prefix)) {
        $lower = substr($lower, strlen($prefix));
        break;
      }
    }
    $lower = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? '';
    $lower = trim($lower);
    if ($lower === '') {
      return NULL;
    }
    return ucfirst($lower);
  }

}
