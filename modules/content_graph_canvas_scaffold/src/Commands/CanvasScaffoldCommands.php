<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold\Commands;

use Drupal\content_graph_canvas_scaffold\CanvasDependencies;
use Drupal\content_graph_canvas_scaffold\CodeComponentScaffoldEmitter;
use Drupal\content_graph_canvas_scaffold\CohesionComponentSchemaReaderInterface;
use Drupal\content_graph_canvas_scaffold\NormalizedComponent;
use Drupal\content_graph_canvas_scaffold\ScaffoldEmissionResult;
use Drupal\content_graph_canvas_scaffold\ScaffoldEmitterInterface;
use Drupal\content_graph_canvas_scaffold\SdcScaffoldEmitter;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Generates Canvas component scaffolds from Cohesion component definitions.
 *
 * Lives in its own submodule (content_graph_canvas_scaffold) because
 * the scaffolder workflow has no runtime dependency on Drupal Canvas
 * or drupal:migrate. Operators running this on a Cohesion-only
 * source site as stage 1 of the ADR-0002 replatform pipeline don't
 * need the heavier dep set of content_graph_canvas_migration.
 *
 * Schema correctness: emitted SDC/Code Component configs are
 * Canvas-installable as-is — top-level `required` array, populated
 * `examples`, concrete object shapes, no Canvas-foreign annotations.
 * Operator-facing prompts that previously lived as `#requires_review`
 * keys in the schema now land in a separate REVIEW_NOTES.md at the
 * output directory root.
 *
 * Twig / JSX side stays barebones (ADR-0005) — single `<div>`
 * wrapper, one inner per prop / slot. Themer / front-end iterates.
 */
final class CanvasScaffoldCommands extends DrushCommands {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CohesionComponentSchemaReaderInterface $schemaReader,
    private readonly SdcScaffoldEmitter $sdcEmitter,
    private readonly CodeComponentScaffoldEmitter $codeEmitter,
  ) {
    parent::__construct();
  }

  /**
   * Generates Canvas component scaffolds from Cohesion components.
   *
   * @usage drush canvas-scaffold:component --output-dir=/tmp/scaffold
   *   Generate SDC scaffolds for every cohesion_component into /tmp/scaffold.
   * @usage drush canvas-scaffold:component --target=code --output-dir=/tmp/jsx
   *   Generate Code Component (JSX) scaffolds. EXPERIMENTAL — Canvas's
   *   code-editor / SWC compile / Redux state pipeline has more moving
   *   parts than SDC; the SDC target is the supported default.
   * @usage drush canvas-scaffold:component --component=cpt_image --output-dir=/tmp/scaffold
   *   Generate just one component scaffold.
   */
  #[CLI\Command(name: 'canvas-scaffold:component', aliases: ['cgcs'])]
  #[CLI\Option(name: 'target', description: 'Scaffold flavor: `sdc` (default, supported) | `code` (EXPERIMENTAL — Code Components / JSX).')]
  #[CLI\Option(name: 'output-dir', description: 'Directory to write scaffold files into. Required.')]
  #[CLI\Option(name: 'component', description: 'Cohesion component id to scaffold (default: all).')]
  #[CLI\Option(name: 'strip-prefix', description: 'Cohesion prefix to strip from generated component names. Default `cpt_`. Pass empty (--strip-prefix=) to keep the original ids verbatim.')]
  public function scaffold(array $options = ['target' => 'sdc', 'output-dir' => '', 'component' => '', 'strip-prefix' => 'cpt_']): int {
    $target = (string) ($options['target'] ?: 'sdc');
    $outputDir = (string) ($options['output-dir'] ?: '');
    $componentFilter = (string) ($options['component'] ?: '');
    $stripPrefix = (string) ($options['strip-prefix'] ?? 'cpt_');

    if ($outputDir === '') {
      $this->io()->error('--output-dir is required. Example: --output-dir=/tmp/canvas-scaffold');
      return DrushCommands::EXIT_FAILURE;
    }
    if (!in_array($target, ['sdc', 'code'], TRUE)) {
      $this->io()->error(sprintf('Unknown --target=%s. Use sdc or code.', $target));
      return DrushCommands::EXIT_FAILURE;
    }

    if ($target === 'code') {
      $this->io()->warning(
        "Target `code` (Code Components / JSX) is EXPERIMENTAL.\n"
        . "Canvas's code-editor pipeline involves SWC compilation, Redux state, and prop-key re-serialization "
        . "(`camelCase(title)`) that the scaffolder has to anticipate exactly. Expect to hand-fix output more "
        . "often than with SDC. SDC is the supported default — use `--target=sdc` (or omit `--target`) unless "
        . "you genuinely need React component composition."
      );
    }

    if (!is_dir($outputDir) && !mkdir($outputDir, 0775, TRUE) && !is_dir($outputDir)) {
      $this->io()->error(sprintf('Could not create output directory: %s', $outputDir));
      return DrushCommands::EXIT_FAILURE;
    }

    if (!$this->entityTypeManager->hasDefinition('cohesion_component')) {
      $this->io()->error('cohesion_component entity type is not available — is the Cohesion module installed?');
      return DrushCommands::EXIT_FAILURE;
    }

    $emitter = $target === 'code' ? $this->codeEmitter : $this->sdcEmitter;
    \assert($emitter instanceof ScaffoldEmitterInterface);

    $components = $this->loadComponents($componentFilter, $stripPrefix);
    if ($components === []) {
      $this->io()->warning('No cohesion_component configs found.');
      return DrushCommands::EXIT_FAILURE;
    }

    /** @var array<string, ScaffoldEmissionResult> $results */
    $results = [];
    $errors = [];
    foreach ($components as $component) {
      try {
        $results[$component->cohesionComponentId] = $emitter->emit($component, $outputDir);
      }
      catch (\Throwable $e) {
        $errors[$component->cohesionComponentId] = $e->getMessage();
      }
    }

    $this->writeReadme($outputDir, $target, $components, $errors);
    $this->writeReviewNotes($outputDir, $target, $results);
    $this->writeDependencies($outputDir, $components);
    $this->renderSummary($outputDir, $results, $errors);

    return $errors === [] ? DrushCommands::EXIT_SUCCESS : DrushCommands::EXIT_FAILURE;
  }

  /**
   * @return list<NormalizedComponent>
   */
  private function loadComponents(string $filter, string $stripPrefix): array {
    $storage = $this->entityTypeManager->getStorage('cohesion_component');
    $entities = $filter !== ''
      ? array_filter([$storage->load($filter)])
      : $storage->loadMultiple();

    $components = [];
    foreach ($entities as $entity) {
      $id = (string) $entity->id();
      $label = method_exists($entity, 'label') ? (string) $entity->label() : $id;
      $uuid = method_exists($entity, 'uuid') ? (string) $entity->uuid() : '';
      $jsonValues = method_exists($entity, 'getJsonValues') ? (string) $entity->getJsonValues() : '';
      if ($jsonValues === '' && method_exists($entity, 'get')) {
        $raw = $entity->get('json_values');
        if (is_string($raw)) {
          $jsonValues = $raw;
        }
      }
      // Cohesion components carry a `category` config field
      // referencing a cohesion_component_category entity. Pass
      // it through; the SDC emitter turns it into `group:`.
      $categoryId = '';
      if (method_exists($entity, 'get')) {
        $rawCategory = $entity->get('category');
        if (is_string($rawCategory)) {
          $categoryId = $rawCategory;
        }
      }
      $components[] = $this->schemaReader->read($id, $label, $uuid, $jsonValues, $stripPrefix, $categoryId);
    }
    return $components;
  }

  /**
   * @param list<NormalizedComponent> $components
   * @param array<string, string> $errors
   */
  private function writeReadme(string $outputDir, string $target, array $components, array $errors): void {
    $lines = [];
    $lines[] = '# Canvas component scaffold output';
    $lines[] = '';
    $lines[] = sprintf('Generated %d component scaffolds (target: `%s`).', count($components), $target);
    $lines[] = '';
    if ($target === 'code') {
      $lines[] = '> ⚠️ **Experimental target.** Code Component (JSX) output goes through Canvas\'s';
      $lines[] = '> code-editor → SWC compile → Redux state pipeline; the scaffolder has to anticipate';
      $lines[] = '> Canvas\'s `camelCase(title)` prop-key convention exactly, and the runtime depends on';
      $lines[] = '> compile-on-save populating `js.compiled`. Expect more hand-fixing than the SDC target.';
      $lines[] = '> SDC is the supported default — use `--target=sdc` (or omit `--target`) unless you need';
      $lines[] = '> React component composition (`<FormattedText>`, imports from `@/lib/*`, etc.).';
      $lines[] = '';
    }
    $lines[] = '## What this is';
    $lines[] = '';
    $lines[] = 'Canvas-installable component scaffolds generated from Cohesion component';
    $lines[] = 'definitions. Schema (`.component.yml` / `canvas.js_component.*.yml`) is';
    $lines[] = 'production-correct as emitted; visual rendering (Twig markup / JSX) is';
    $lines[] = 'intentionally barebones so the themer / front-end dev iterates.';
    $lines[] = '';
    $lines[] = '## Output shape';
    $lines[] = '';
    if ($target === 'sdc') {
      $lines[] = '```';
      $lines[] = 'components/';
      $lines[] = '  <name>/';
      $lines[] = '    <name>.component.yml   # SDC schema (props + slots)';
      $lines[] = '    <name>.twig            # barebones template';
      $lines[] = '```';
      $lines[] = '';
      $lines[] = 'Copy `components/` into a Drupal theme directory on the destination site';
      $lines[] = '(themes/custom/<your_theme>/components/), then `drush cr`. Drupal core SDC';
      $lines[] = 'auto-discovers them and Canvas picks them up in the page editor.';
    }
    else {
      $lines[] = '```';
      $lines[] = 'config/install/';
      $lines[] = '  canvas.js_component.<name>.yml   # js_component config entity';
      $lines[] = '```';
      $lines[] = '';
      $lines[] = 'Bundle the `config/install/` directory inside a custom module on the';
      $lines[] = 'destination site, then `drush en <module>`. Drupal imports the config';
      $lines[] = 'entities; Canvas registers them.';
      $lines[] = '';
      $lines[] = '### ⚠️ Known limitation: js.compiled is empty';
      $lines[] = '';
      $lines[] = 'Canvas needs `js.compiled` populated to render Code Components at runtime.';
      $lines[] = 'This scaffolder ships SOURCE only — Canvas compiles on save in the';
      $lines[] = 'editor. After import, open each generated component once in the Canvas';
      $lines[] = 'code editor (or run Canvas\'s build/push workflow) so it compiles and';
      $lines[] = 'stores the runtime module. Until then the components won\'t render.';
      $lines[] = '';
      $lines[] = 'A future companion command (`canvas-scaffold:compile-jsx`) will shell';
      $lines[] = 'out to Canvas\'s CLI (Node + SWC) to populate compiled output without';
      $lines[] = 'requiring per-component editing.';
    }
    $lines[] = '';
    $lines[] = '## Operator next steps';
    $lines[] = '';
    $lines[] = '1. Review `REVIEW_NOTES.md` at this directory root for per-prop prompts';
    $lines[] = '   (e.g. selects whose options weren\'t extracted, wysiwyg props needing';
    $lines[] = '   a text-format binding).';
    if ($target === 'sdc') {
      $lines[] = '2. Iterate the Twig in each `<name>.twig`. Generated `<div>` wrappers are';
      $lines[] = '   placeholders — replace with the semantic markup your design needs.';
    }
    else {
      $lines[] = '2. Iterate the JSX in each `canvas.js_component.<name>.yml` (the `js.original`';
      $lines[] = '   field). Generated `<div>` wrappers are placeholders.';
      $lines[] = '3. After import, open each component in Canvas\'s code editor once to';
      $lines[] = '   trigger compile-on-save (until the compile-jsx companion command ships).';
    }
    if ($errors !== []) {
      $lines[] = '';
      $lines[] = '## Errors during scaffolding';
      $lines[] = '';
      foreach ($errors as $id => $msg) {
        $lines[] = sprintf('- **%s** — %s', $id, $msg);
      }
    }
    $lines[] = '';
    $lines[] = '## Generated components';
    $lines[] = '';
    foreach ($components as $c) {
      $lines[] = sprintf('- `%s` — %s (%d props, %d slots)', $c->cohesionComponentId, $c->label, count($c->fields), count($c->slots));
    }
    $lines[] = '';
    file_put_contents($outputDir . '/README.md', implode("\n", $lines) . "\n");
  }

  /**
   * Writes REVIEW_NOTES.md aggregating per-prop prompts across every
   * scaffolded component. Component sections only appear when at
   * least one of their props produced a note.
   *
   * @param array<string, ScaffoldEmissionResult> $results
   */
  private function writeReviewNotes(string $outputDir, string $target, array $results): void {
    $lines = [];
    $lines[] = '# Review notes';
    $lines[] = '';
    $lines[] = 'Per-prop prompts surfaced during scaffold generation. Each one points at';
    $lines[] = 'a place where the operator should review the emitted schema and either';
    $lines[] = 'accept the default or adjust it (e.g. provide enum values, pick a';
    $lines[] = 'concrete image shape, adjust an entity-reference target type).';
    $lines[] = '';
    $lines[] = sprintf('Target: `%s`', $target);
    $lines[] = '';

    $any = FALSE;
    foreach ($results as $componentId => $result) {
      if ($result->reviewNotes === []) {
        continue;
      }
      $any = TRUE;
      $lines[] = sprintf('## %s', $componentId);
      $lines[] = '';
      foreach ($result->reviewNotes as $note) {
        $lines[] = '- ' . $note;
      }
      $lines[] = '';
    }

    if (!$any) {
      $lines[] = '*No review prompts surfaced — every prop translated to a concrete Canvas-installable shape.*';
      $lines[] = '';
    }

    file_put_contents($outputDir . '/REVIEW_NOTES.md', implode("\n", $lines) . "\n");
  }

  /**
   * Writes DEPENDENCIES.md aggregating every external reference
   * found in the scaffolded components' canvas trees.
   *
   * Each section maps to a different transport mechanism:
   *
   * - Drupal blocks: standard `drush config:export:single
   *   block.block.<id>` on source / `drush cim` on destination.
   * - Views: same pattern, `views.view.<id>`.
   * - Custom Cohesion render elements: NOT exportable as config;
   *   require engineering work to port to Canvas equivalents.
   * - Other Cohesion components referenced as composites: no
   *   action required, those were scaffolded in this same run.
   *
   * Pre-formatted as copy-pasteable drush commands so operators
   * don't have to look up exact config-name conventions.
   *
   * @param list<NormalizedComponent> $components
   */
  private function writeDependencies(string $outputDir, array $components): void {
    [$drupalBlocks, $viewUids, $compositeRefs, $customUids] = $this->aggregateDependencies($components);
    $componentIds = array_map(
      static fn (NormalizedComponent $c): string => $c->cohesionComponentId,
      $components,
    );
    $scaffoldedSet = array_flip($componentIds);

    $lines = [];
    $lines[] = '# Transport dependencies';
    $lines[] = '';
    $lines[] = 'These external references showed up in the scaffolded components\'';
    $lines[] = 'canvas trees. They\'re NOT Cohesion-component-shaped, so the scaffolder';
    $lines[] = 'cannot generate Canvas equivalents for them — they need to travel to';
    $lines[] = 'the destination site through their own transport mechanisms.';
    $lines[] = '';
    $lines[] = 'Run the export commands below on the source site, copy the resulting';
    $lines[] = 'YAML into your destination\'s config sync directory, and `drush cim`.';
    $lines[] = '';

    if ($drupalBlocks !== []) {
      $lines[] = sprintf('## Drupal block plugins (%d)', count($drupalBlocks));
      $lines[] = '';
      $lines[] = 'Referenced by Cohesion components in this scaffold. Canvas exposes';
      $lines[] = 'every registered Drupal block as a Canvas component automatically';
      $lines[] = '(`canvas.component.block.<id>`), so the operator just needs the';
      $lines[] = 'block plugin to exist on the destination.';
      $lines[] = '';
      $lines[] = '```bash';
      foreach ($drupalBlocks as $blockId) {
        $lines[] = sprintf('drush config:export:single block.block.%s', $blockId);
      }
      $lines[] = '```';
      $lines[] = '';
    }

    if ($viewUids !== []) {
      $lines[] = sprintf('## View elements (%d)', count($viewUids));
      $lines[] = '';
      $lines[] = 'Cohesion view-element render nodes detected. Each one typically';
      $lines[] = 'wraps a Drupal View. The scaffolder can\'t tell which View(s)';
      $lines[] = 'without runtime inspection — identify them by editing the source';
      $lines[] = 'cohesion_component in the Site Studio UI and noting the View';
      $lines[] = 'machine name. Then export:';
      $lines[] = '';
      $lines[] = '```bash';
      $lines[] = 'drush config:export:single views.view.<your_view_machine_name>';
      $lines[] = '```';
      $lines[] = '';
      $lines[] = 'View-element UIDs encountered: ' . implode(', ', $viewUids);
      $lines[] = '';
    }

    if ($customUids !== []) {
      $lines[] = sprintf('## Custom Cohesion render elements (%d) — NOT exportable', count($customUids));
      $lines[] = '';
      $lines[] = '**Engineering work required.** These are customer-owned PHP plugin';
      $lines[] = 'code from the source Cohesion module. They can\'t be exported as';
      $lines[] = 'Drupal config; the destination needs an equivalent implementation';
      $lines[] = '(typically a new Canvas SDC, Code Component, or block plugin).';
      $lines[] = '';
      foreach ($customUids as $uid) {
        $lines[] = sprintf('- `%s`', $uid);
      }
      $lines[] = '';
    }

    if ($compositeRefs !== []) {
      // Split into refs that ARE in the scaffold output vs refs that aren't.
      $inScaffold = [];
      $missingFromScaffold = [];
      foreach ($compositeRefs as $ref) {
        if (isset($scaffoldedSet[$ref])) {
          $inScaffold[] = $ref;
        }
        else {
          $missingFromScaffold[] = $ref;
        }
      }
      if ($inScaffold !== []) {
        $lines[] = sprintf('## Composite Cohesion components (%d) — already scaffolded', count($inScaffold));
        $lines[] = '';
        $lines[] = 'These were scaffolded in this same run. No separate transport';
        $lines[] = 'action required beyond moving the scaffold output to the';
        $lines[] = 'destination.';
        $lines[] = '';
        foreach ($inScaffold as $ref) {
          $lines[] = sprintf('- `%s`', $ref);
        }
        $lines[] = '';
      }
      if ($missingFromScaffold !== []) {
        $lines[] = sprintf('## Composite Cohesion components (%d) — referenced but NOT scaffolded', count($missingFromScaffold));
        $lines[] = '';
        $lines[] = 'Other scaffolded components reference these `componentId`s but the';
        $lines[] = 'scaffolder didn\'t encounter them — they may have been disabled,';
        $lines[] = 'deleted, or excluded by a `--component` filter. Verify they\'re';
        $lines[] = 'expected to be missing.';
        $lines[] = '';
        foreach ($missingFromScaffold as $ref) {
          $lines[] = sprintf('- `%s`', $ref);
        }
        $lines[] = '';
      }
    }

    if ($drupalBlocks === [] && $viewUids === [] && $customUids === [] && $compositeRefs === []) {
      $lines[] = '*No external transport dependencies surfaced — every scaffolded';
      $lines[] = 'component uses only built-in Cohesion primitives.*';
      $lines[] = '';
    }

    file_put_contents($outputDir . '/DEPENDENCIES.md', implode("\n", $lines) . "\n");
  }

  /**
   * Aggregates per-component CanvasDependencies into deduplicated lists.
   *
   * @param list<NormalizedComponent> $components
   *
   * @return array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>}
   *   Tuple of [drupalBlocks, viewUids, compositeRefs, customUids].
   */
  private function aggregateDependencies(array $components): array {
    $drupalBlocks = [];
    $viewUids = [];
    $compositeRefs = [];
    $customUids = [];
    foreach ($components as $component) {
      $deps = $component->canvasDependencies;
      if (!$deps instanceof CanvasDependencies) {
        continue;
      }
      foreach ($deps->drupalBlockPluginIds as $id) {
        $drupalBlocks[$id] = TRUE;
      }
      foreach ($deps->viewElementUids as $uid) {
        $viewUids[$uid] = TRUE;
      }
      foreach ($deps->cohesionComponentRefs as $ref) {
        $compositeRefs[$ref] = TRUE;
      }
      foreach ($deps->customRenderElementUids as $uid) {
        $customUids[$uid] = TRUE;
      }
    }
    return [
      array_keys($drupalBlocks),
      array_keys($viewUids),
      array_keys($compositeRefs),
      array_keys($customUids),
    ];
  }

  /**
   * @param array<string, ScaffoldEmissionResult> $results
   * @param array<string, string> $errors
   */
  private function renderSummary(string $outputDir, array $results, array $errors): void {
    $totalFiles = 0;
    $totalNotes = 0;
    foreach ($results as $result) {
      $totalFiles += count($result->filesWritten);
      $totalNotes += count($result->reviewNotes);
    }
    $this->io()->success(sprintf(
      'Scaffolded %d components (%d files) into %s',
      count($results),
      $totalFiles,
      $outputDir,
    ));
    if ($totalNotes > 0) {
      $this->io()->note(sprintf('%d review prompt(s) — see REVIEW_NOTES.md.', $totalNotes));
    }
    $this->io()->note('Transport dependencies enumerated in DEPENDENCIES.md.');
    if ($errors !== []) {
      $this->io()->warning(sprintf('%d component(s) failed — see README.md for details.', count($errors)));
    }
  }

}
