<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Scaffold;

use Drupal\content_graph_canvas_migration\Scaffold\CodeComponentScaffoldEmitter;
use Drupal\content_graph_canvas_migration\Scaffold\NormalizedComponent;
use Drupal\content_graph_canvas_migration\Scaffold\NormalizedField;
use Drupal\content_graph_canvas_migration\Scaffold\NormalizedSlot;
use Drupal\content_graph_canvas_migration\Scaffold\PropTranslator;
use Drupal\content_graph_canvas_migration\Scaffold\SdcScaffoldEmitter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Scaffold\SdcScaffoldEmitter
 * @covers \Drupal\content_graph_canvas_migration\Scaffold\CodeComponentScaffoldEmitter
 */
#[Group('content_graph_canvas_migration')]
final class EmitterTest extends TestCase {

  private string $outputDir;

  protected function setUp(): void {
    parent::setUp();
    $this->outputDir = sys_get_temp_dir() . '/cgcm-test-' . uniqid('', TRUE);
    mkdir($this->outputDir, 0775, TRUE);
  }

  protected function tearDown(): void {
    parent::tearDown();
    $this->rrmdir($this->outputDir);
  }

  public function testSdcEmitterWritesSchemaAndTwigFiles(): void {
    $component = $this->sampleComponent('cpt_hero', 'Hero', [
      ['form-input', 'heading', 'Heading'],
      ['form-wysiwyg', 'body', 'Body'],
    ], [['cta-uuid', 'cta', 'CTA']]);

    $emitter = new SdcScaffoldEmitter(new PropTranslator());
    $files = $emitter->emit($component, $this->outputDir);

    $this->assertContains('components/cpt_hero/cpt_hero.component.yml', $files);
    $this->assertContains('components/cpt_hero/cpt_hero.twig', $files);
    $this->assertFileExists($this->outputDir . '/components/cpt_hero/cpt_hero.component.yml');
    $this->assertFileExists($this->outputDir . '/components/cpt_hero/cpt_hero.twig');
  }

  public function testSdcSchemaIncludesAllPropsAndSlots(): void {
    $component = $this->sampleComponent('cpt_hero', 'Hero', [
      ['form-input', 'heading', 'Heading'],
    ], [['cta-uuid', 'cta', 'CTA']]);

    $emitter = new SdcScaffoldEmitter(new PropTranslator());
    $emitter->emit($component, $this->outputDir);

    $schemaContent = file_get_contents($this->outputDir . '/components/cpt_hero/cpt_hero.component.yml');
    $this->assertStringContainsString('heading:', $schemaContent);
    $this->assertStringContainsString('slots:', $schemaContent);
    $this->assertStringContainsString('cta:', $schemaContent);
  }

  public function testSdcTwigEmitsDivPerPropAndBlockPerSlot(): void {
    $component = $this->sampleComponent('cpt_hero', 'Hero', [
      ['form-input', 'heading', 'Heading'],
      ['form-input', 'subtitle', 'Subtitle'],
    ], [['cta-uuid', 'cta', 'CTA']]);

    $emitter = new SdcScaffoldEmitter(new PropTranslator());
    $emitter->emit($component, $this->outputDir);

    $twig = file_get_contents($this->outputDir . '/components/cpt_hero/cpt_hero.twig');
    $this->assertStringContainsString('<div>{{ heading }}</div>', $twig);
    $this->assertStringContainsString('<div>{{ subtitle }}</div>', $twig);
    $this->assertStringContainsString('{% block cta %}{% endblock %}', $twig);
  }

  public function testCodeEmitterWritesJsComponentConfigFile(): void {
    $component = $this->sampleComponent('cpt_hero', 'Hero', [
      ['form-input', 'heading', 'Heading'],
    ], []);

    $emitter = new CodeComponentScaffoldEmitter(new PropTranslator());
    $files = $emitter->emit($component, $this->outputDir);

    $this->assertContains('config/install/canvas.js_component.cpt_hero.yml', $files);
    $this->assertFileExists($this->outputDir . '/config/install/canvas.js_component.cpt_hero.yml');
  }

  public function testCodeComponentYamlIncludesJsxSourceInJsOriginal(): void {
    $component = $this->sampleComponent('cpt_hero', 'Hero', [
      ['form-input', 'heading', 'Heading'],
      ['form-input', 'subtitle', 'Subtitle'],
    ], [['cta-uuid', 'cta', 'CTA']]);

    $emitter = new CodeComponentScaffoldEmitter(new PropTranslator());
    $emitter->emit($component, $this->outputDir);

    $yaml = file_get_contents($this->outputDir . '/config/install/canvas.js_component.cpt_hero.yml');
    $this->assertStringContainsString('machineName: cpt_hero', $yaml);
    $this->assertStringContainsString('const CptHero', $yaml);
    $this->assertStringContainsString('{ heading, subtitle, cta }', $yaml);
    $this->assertStringContainsString('<div>{heading}</div>', $yaml);
    $this->assertStringContainsString('<div>{cta}</div>', $yaml);
    $this->assertStringContainsString('export default CptHero', $yaml);
  }

  public function testSanitizationConvertsHyphenatedMachineNamesForJsx(): void {
    $component = $this->sampleComponent('cpt_image', 'Image', [
      ['form-select', 'image-size', 'Image size'],
      ['form-input', 'alt-tag', 'Alt'],
    ], []);

    $emitter = new CodeComponentScaffoldEmitter(new PropTranslator());
    $emitter->emit($component, $this->outputDir);

    $yaml = file_get_contents($this->outputDir . '/config/install/canvas.js_component.cpt_image.yml');
    $this->assertStringContainsString('{ image_size, alt_tag }', $yaml);
    $this->assertStringContainsString('{image_size}', $yaml);
    $this->assertStringContainsString('image_size:', $yaml);
  }

  /**
   * @param list<array{string, string, string}> $fieldSpecs (uid, machineName, title)
   * @param list<array{string, string, string}> $slotSpecs (uuid, machineName, title)
   */
  private function sampleComponent(
    string $cohesionId,
    string $label,
    array $fieldSpecs,
    array $slotSpecs,
  ): NormalizedComponent {
    $fields = [];
    foreach ($fieldSpecs as [$uid, $machineName, $title]) {
      $fields[] = new NormalizedField(
        cohesionFieldUuid: 'fld-' . $machineName,
        machineName: $machineName,
        title: $title,
        formFieldUid: $uid,
        modelType: NULL,
        settings: [],
        required: FALSE,
        translate: FALSE,
        defaultValue: NULL,
        requiresReview: FALSE,
      );
    }
    $slots = [];
    foreach ($slotSpecs as [$uuid, $machineName, $title]) {
      $slots[] = new NormalizedSlot(
        cohesionDropzoneUuid: $uuid,
        machineName: $machineName,
        title: $title,
      );
    }
    return new NormalizedComponent(
      cohesionComponentId: $cohesionId,
      cohesionUuid: 'comp-uuid-' . $cohesionId,
      label: $label,
      targetMachineName: $cohesionId,
      fields: $fields,
      slots: $slots,
    );
  }

  private function rrmdir(string $dir): void {
    if (!is_dir($dir)) {
      return;
    }
    foreach (scandir($dir) as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $path = $dir . '/' . $item;
      is_dir($path) ? $this->rrmdir($path) : unlink($path);
    }
    rmdir($dir);
  }

}
