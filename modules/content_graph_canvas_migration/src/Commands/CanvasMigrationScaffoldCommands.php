<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Commands;

use Drupal\content_graph_canvas_migration\Scaffold\CodeComponentScaffoldEmitter;
use Drupal\content_graph_canvas_migration\Scaffold\CohesionComponentSchemaReaderInterface;
use Drupal\content_graph_canvas_migration\Scaffold\NormalizedComponent;
use Drupal\content_graph_canvas_migration\Scaffold\ScaffoldEmitterInterface;
use Drupal\content_graph_canvas_migration\Scaffold\SdcScaffoldEmitter;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Generates Canvas component scaffolds from Cohesion component definitions.
 *
 * v1 slice (per ADR-0005) — hardcoded prop translation table,
 * barebones source-only output. When Phase 1.5b/c lands properly,
 * this command stays but the translation gains a plugin layer.
 *
 * Two output flavors:
 *
 * - `--target=sdc` (default) — emits one
 *   `components/<name>/<name>.component.yml` + `<name>.twig` per
 *   Cohesion component into the chosen output directory. Drop the
 *   `components/` directory into a Drupal theme to register them.
 * - `--target=code` — emits one
 *   `config/install/canvas.js_component.<name>.yml` per Cohesion
 *   component carrying JSX source. Drop `config/install/` into a
 *   Drupal module and `drush en <module>` to register them.
 *
 * Both targets produce identical structural output: outer `<div>`,
 * one inner `<div>` per prop echoing the value, one inner `<div>`
 * per slot with the block / slot variable. No styling, no
 * semantic HTML, no opinions. Themer / front-end iterates.
 */
final class CanvasMigrationScaffoldCommands extends DrushCommands {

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
   * @usage drush canvas-migrate:scaffold --output-dir=/tmp/scaffold
   *   Generate SDC scaffolds for every cohesion_component into /tmp/scaffold.
   * @usage drush canvas-migrate:scaffold --target=code --output-dir=/tmp/jsx
   *   Generate Code Component (JSX) scaffolds.
   * @usage drush canvas-migrate:scaffold --component=cpt_image --output-dir=/tmp/scaffold
   *   Generate just one component scaffold.
   */
  #[CLI\Command(name: 'canvas-migrate:scaffold', aliases: ['cgcms'])]
  #[CLI\Option(name: 'target', description: 'Scaffold flavor: sdc (default) | code.')]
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

    $written = [];
    $errors = [];
    foreach ($components as $component) {
      try {
        $files = $emitter->emit($component, $outputDir);
        $written[$component->cohesionComponentId] = $files;
      }
      catch (\Throwable $e) {
        $errors[$component->cohesionComponentId] = $e->getMessage();
      }
    }

    $this->writeReadme($outputDir, $target, $components, $errors);
    $this->renderSummary($outputDir, $written, $errors);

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
      // Fallback: read via get() in case the method isn't exposed.
      if ($jsonValues === '' && method_exists($entity, 'get')) {
        $raw = $entity->get('json_values');
        if (is_string($raw)) {
          $jsonValues = $raw;
        }
      }
      $components[] = $this->schemaReader->read($id, $label, $uuid, $jsonValues, $stripPrefix);
    }
    return $components;
  }

  /**
   * @param list<NormalizedComponent> $components
   * @param array<string, string> $errors
   */
  private function writeReadme(string $outputDir, string $target, array $components, array $errors): void {
    $lines = [];
    $lines[] = '# Canvas migration scaffold output';
    $lines[] = '';
    $lines[] = sprintf('Generated %d component scaffolds (target: `%s`).', count($components), $target);
    $lines[] = '';
    $lines[] = '## What this is';
    $lines[] = '';
    $lines[] = 'Barebones starting points for Canvas components, generated from Cohesion';
    $lines[] = 'component definitions. Each file declares the prop and slot CONTRACT only —';
    $lines[] = 'visual rendering (markup, styles, accessibility) is the themer / front-end';
    $lines[] = "dev's responsibility to fill in.";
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
      $lines[] = 'Copy `components/` into a Drupal theme directory to register the components.';
    }
    else {
      $lines[] = '```';
      $lines[] = 'config/install/';
      $lines[] = '  canvas.js_component.<name>.yml   # js_component config entity';
      $lines[] = '```';
      $lines[] = '';
      $lines[] = 'Copy `config/install/` into a Drupal module, then either enable the module';
      $lines[] = 'fresh (`drush en <module>`) or stage the configs and run `drush cim`. Canvas';
      $lines[] = 'compiles the JSX source on save — no build step needed at import time.';
    }
    $lines[] = '';
    $lines[] = '## Operator next steps';
    $lines[] = '';
    $lines[] = '1. **Review `#requires_review` annotations.** Grep for them — they mark fields';
    $lines[] = '   where the translator picked a placeholder type (selects with no enum,';
    $lines[] = '   images without a target shape, custom Cohesion elements).';
    $lines[] = '2. **Fill in select enums.** form-select fields land with empty `enum: []`;';
    $lines[] = '   read the original Cohesion config and copy the option list.';
    $lines[] = '3. **Decide image shape.** `form-image` props default to generic `object` — pick';
    $lines[] = '   whether your theme uses `{src, alt}`, `{target_id, alt}`, etc.';
    $lines[] = '4. **Iterate the markup.** The generated `<div>` wrappers are intentional non-';
    $lines[] = '   semantic placeholders. Replace with `<h1>`, `<picture>`, `<article>`, aria';
    $lines[] = '   attributes, etc., as the design demands.';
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
   * @param array<string, list<string>> $written
   * @param array<string, string> $errors
   */
  private function renderSummary(string $outputDir, array $written, array $errors): void {
    $totalFiles = 0;
    foreach ($written as $files) {
      $totalFiles += count($files);
    }
    $this->io()->success(sprintf(
      'Scaffolded %d components (%d files) into %s',
      count($written),
      $totalFiles,
      $outputDir,
    ));
    if ($errors !== []) {
      $this->io()->warning(sprintf('%d components failed — see README.md for details.', count($errors)));
    }
  }

}
