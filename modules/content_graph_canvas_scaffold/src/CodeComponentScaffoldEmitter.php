<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

use Symfony\Component\Yaml\Yaml;

/**
 * Emits a Canvas Code Component (`js_component` config entity).
 *
 * The js_component YAML config (machineName, name, required[],
 * props schemas, slots, dependencies, dataDependencies, css fields)
 * follows Canvas's expectations exactly:
 *
 * - Top-level `required` is the source of truth for required-ness;
 *   per-prop `required: true` is never emitted.
 * - Every prop emits a populated `examples` array (Canvas validation
 *   rejects required props without examples).
 * - Object props use concrete shapes — image as `$ref:
 *   json-schema-definitions://canvas.module/image`, link as
 *   `{url, title}` object with example.
 * - Empty `enum: []` is never emitted; either a populated enum +
 *   meta:enum from extracted Cohesion options, or no enum key.
 * - Empty `dependencies` / `dataDependencies` use `{}` (empty map),
 *   not `null` or `[]` — matches Canvas's existing config shapes.
 *
 * **Known limitation: `js.compiled` is emitted empty.** Canvas's
 * runtime requires compiled JS to render Code Components. This
 * scaffolder ships SOURCE only; the operator triggers Canvas's
 * compile-on-save by editing once in the Canvas code editor on the
 * destination site. Direct config import alone does NOT trigger
 * compile. A future `canvas-scaffold:compile-jsx` companion drush
 * command will shell out to Canvas's CLI (Node + SWC) to populate
 * compiled output.
 *
 * JSX markup (the body of js.original) stays barebones per
 * ADR-0005 — destructured props inside a single `<div>` wrapper,
 * one inner `<div>` per prop / slot, no styling, no semantic HTML,
 * no opinions. Front-end dev rewrites with real markup. Object
 * props (image, link) will visually render as `[object Object]` in
 * the editor preview until the front-end dev replaces the
 * placeholder with field-aware markup (e.g.
 * `<img src={image.src} alt={image.alt} />`).
 */
final readonly class CodeComponentScaffoldEmitter implements ScaffoldEmitterInterface {

  public function __construct(
    private PropTranslatorInterface $translator,
  ) {
  }

  public function emit(NormalizedComponent $component, string $outputDir): ScaffoldEmissionResult {
    $name = $component->targetMachineName;
    $dir = $outputDir . '/config/install';
    if (!is_dir($dir) && !mkdir($dir, 0775, TRUE) && !is_dir($dir)) {
      throw new \RuntimeException(sprintf('Could not create directory: %s', $dir));
    }

    $relPath = 'config/install/canvas.js_component.' . $name . '.yml';
    $absPath = $outputDir . '/' . $relPath;

    [$configYaml, $notes] = $this->buildConfigYaml($component);
    file_put_contents($absPath, $configYaml);

    return new ScaffoldEmissionResult(
      filesWritten: [$relPath],
      reviewNotes: $notes,
    );
  }

  /**
   * @return array{0: string, 1: list<string>}
   */
  private function buildConfigYaml(NormalizedComponent $component): array {
    $props = [];
    $required = [];
    $slots = [];
    $notes = [];
    $propKeys = $this->resolvePropKeys($component);

    foreach ($component->fields as $field) {
      $propName = $propKeys[$field->cohesionFieldUuid];
      $translation = $this->translator->translate($field, PropTranslatorInterface::TARGET_CODE);
      $props[$propName] = $translation->schema;
      if ($field->required) {
        $required[] = $propName;
      }
      if ($translation->reviewNote !== NULL) {
        $notes[] = $translation->reviewNote;
      }
    }
    $notes = [...$component->componentLevelNotes, ...$notes];

    // Slots include an `examples` array — matches Canvas's
    // canvas_test_code_components_with_slots reference fixture
    // (slots can carry their own preview placeholder).
    foreach ($component->slots as $slot) {
      $slots[$slot->machineName] = [
        'title' => $slot->title,
        'examples' => ['<p>' . $slot->title . ' example content</p>'],
      ];
    }

    // Top-level key layout matches Canvas's
    // canvas.js_component.hero.yml reference fixture:
    //   - `dependencies` / `props` / `slots` / `dataDependencies` =
    //     empty map `{  }` (schema types are mapping)
    //   - `required` = sequence; omit the key when empty rather
    //     than emitting `{  }` (which violates the sequence type).
    //   - `block_override: null` — null literal, per fixture.
    $config = [
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => new \stdClass(),
      'machineName' => $component->targetMachineName,
      'name' => $component->label,
      'block_override' => NULL,
    ];
    if ($required !== []) {
      $config['required'] = $required;
    }
    $config['props'] = $props === [] ? new \stdClass() : $props;
    $config['slots'] = $slots === [] ? new \stdClass() : $slots;
    $config['js'] = [
      'original' => $this->buildJsx($component, $propKeys),
      'compiled' => '',
    ];
    $config['css'] = [
      'original' => '',
      'compiled' => '',
    ];
    $config['dataDependencies'] = new \stdClass();

    $banner = $this->banner($component);
    $yaml = Yaml::dump($config, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_OBJECT_AS_MAP);
    return [$banner . $yaml, $notes];
  }

  /**
   * Resolves the prop key for every field, handling collisions when
   * two Cohesion fields produce the same camelCased title (e.g. two
   * fields both titled "Select"). First occurrence wins the bare
   * key; subsequent ones get `2`, `3`, ... appended.
   *
   * Indexed by `cohesionFieldUuid` so the emitter and JSX builder
   * agree on which physical field gets which key.
   *
   * @return array<string, string>
   *   Map of cohesionFieldUuid → resolved prop key.
   */
  private function resolvePropKeys(NormalizedComponent $component): array {
    $keys = [];
    $used = [];
    foreach ($component->fields as $field) {
      $base = $field->codeComponentPropKey();
      $name = $base;
      $suffix = 2;
      while (isset($used[$name])) {
        $name = $base . $suffix;
        $suffix++;
      }
      $used[$name] = TRUE;
      $keys[$field->cohesionFieldUuid] = $name;
    }
    return $keys;
  }

  /**
   * Barebones JSX markup per ADR-0005.
   *
   * Destructured props inside a single <div> wrapper, one inner
   * <div> per prop / slot. Props with `contentMediaType: text/html`
   * are wrapped in `<FormattedText>` — matches Canvas's own
   * canvas.js_component.hero.yml reference fixture. Without the
   * wrapper, React escapes the HTML string and the prop appears to
   * have no output (or shows the literal markup as text).
   *
   * @param array<string, string> $propKeys
   *   Map of cohesionFieldUuid → resolved prop key (from
   *   `resolvePropKeys()`). Same keys appear in both the destructure
   *   and the body so the JSX is consistent with the schema.
   */
  private function buildJsx(NormalizedComponent $component, array $propKeys): string {
    $componentName = $this->jsxComponentName($component->targetMachineName);
    $hasFormattedText = FALSE;
    foreach ($component->fields as $field) {
      if ($this->fieldNeedsFormattedText($field)) {
        $hasFormattedText = TRUE;
        break;
      }
    }

    $destructureParts = [];
    foreach ($component->fields as $field) {
      $destructureParts[] = $propKeys[$field->cohesionFieldUuid];
    }
    foreach ($component->slots as $slot) {
      $destructureParts[] = $slot->machineName;
    }
    $destructured = $destructureParts === [] ? '' : ' ' . implode(', ', $destructureParts) . ' ';

    $lines = [];
    $lines[] = sprintf('// Generated from Cohesion component "%s" (id: %s).', $component->label, $component->cohesionComponentId);
    $lines[] = '// Barebones scaffold — front-end dev rewrites with real markup.';
    $lines[] = '// See REVIEW_NOTES.md at the output directory root for context.';
    $lines[] = '//';
    $lines[] = '// NOTE: This file ships SOURCE only. Canvas compiles on save —';
    $lines[] = '// after importing the config on the destination site, open this';
    $lines[] = '// component once in the Canvas code editor to populate js.compiled.';
    $lines[] = '';
    if ($hasFormattedText) {
      $lines[] = "import FormattedText from '@/lib/FormattedText';";
      $lines[] = '';
    }
    $lines[] = sprintf('const %s = ({%s}) => {', $componentName, $destructured);
    $lines[] = '  return (';
    $lines[] = '    <div>';
    foreach ($component->fields as $field) {
      $propKey = $propKeys[$field->cohesionFieldUuid];
      if ($this->fieldNeedsFormattedText($field)) {
        $lines[] = sprintf('      <div><FormattedText>{%s}</FormattedText></div>', $propKey);
      }
      else {
        $lines[] = sprintf('      <div>{%s}</div>', $propKey);
      }
    }
    foreach ($component->slots as $slot) {
      $lines[] = sprintf('      <div>{%s}</div>', $slot->machineName);
    }
    $lines[] = '    </div>';
    $lines[] = '  );';
    $lines[] = '};';
    $lines[] = '';
    $lines[] = sprintf('export default %s;', $componentName);
    return implode("\n", $lines) . "\n";
  }

  /**
   * Whether a field's translated schema is text/html → JSX needs
   * `<FormattedText>` wrapping or React will render escaped HTML.
   *
   * Mirrors PropTranslator's wysiwygProp() — `form-wysiwyg` (and
   * future text/html-emitting uids) get HTML-rendering treatment.
   * Checking the form-field uid here rather than re-running the
   * translator keeps the JSX builder side-effect-free.
   */
  private function fieldNeedsFormattedText(NormalizedField $field): bool {
    return $field->formFieldUid === 'form-wysiwyg';
  }

  private function jsxComponentName(string $machineName): string {
    $parts = explode('_', $machineName);
    return implode('', array_map(static fn (string $part): string => ucfirst($part), $parts));
  }

  private function banner(NormalizedComponent $component): string {
    return sprintf(
      "# Generated by drush canvas-scaffold:component from Cohesion component\n" .
      "# id: %s\n" .
      "# uuid: %s\n" .
      "# js.compiled is intentionally empty — Canvas compiles on save\n" .
      "# (open this component once in the Canvas code editor after import).\n\n",
      $component->cohesionComponentId,
      $component->cohesionUuid,
    );
  }

}
