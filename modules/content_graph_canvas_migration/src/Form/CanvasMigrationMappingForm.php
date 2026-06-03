<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Form;

use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Add/edit form for Cohesion → Canvas mappings.
 *
 * Field-mapping and slot-mapping are operator-authored multiline
 * text — one `<uuid>: <prop_name>` per line. Storing them as
 * structured array data in the config entity but accepting a
 * line-oriented edit surface keeps the UI workable for the typical
 * Cohesion component (5–15 fields) without requiring an
 * AJAX-driven row repeater. Operators who automate this via
 * config-sync edit YAML directly anyway.
 */
final class CanvasMigrationMappingForm extends EntityForm {

  public function __construct(
    private readonly EntityTypeManagerInterface $etm,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $entity = $this->entity;
    if (!$entity instanceof CanvasMigrationMappingInterface) {
      return $form;
    }

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#default_value' => $entity->label() ?? '',
      '#required' => TRUE,
      '#description' => $this->t('Operator-facing label. e.g. "Hero (Cohesion ECT)".'),
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $entity->id() ?? '',
      '#machine_name' => [
        'exists' => '\\Drupal\\content_graph_canvas_migration\\Entity\\CanvasMigrationMapping::load',
      ],
      '#disabled' => !$entity->isNew(),
    ];

    $form['source_builder'] = [
      '#type' => 'select',
      '#title' => $this->t('Source page builder'),
      '#options' => [
        CanvasMigrationMappingInterface::SOURCE_COHESION => $this->t('Site Studio (Cohesion)'),
        CanvasMigrationMappingInterface::SOURCE_LAYOUT_BUILDER => $this->t('Layout Builder (not yet implemented)'),
        CanvasMigrationMappingInterface::SOURCE_PARAGRAPHS => $this->t('Paragraphs (not yet implemented)'),
        CanvasMigrationMappingInterface::SOURCE_BRICKS => $this->t('Bricks (not yet implemented)'),
      ],
      '#default_value' => $entity->getSourceBuilder() ?: CanvasMigrationMappingInterface::SOURCE_COHESION,
      '#required' => TRUE,
      '#description' => $this->t('Which page builder this mapping translates from. v1 only supports Cohesion; other walkers land later.'),
    ];

    $form['source_type_id'] = $this->sourceTypeIdElement(
      $entity->getSourceBuilder() ?: CanvasMigrationMappingInterface::SOURCE_COHESION,
      $entity->getSourceTypeId(),
    );

    $form['canvas_component_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Target Canvas component'),
      '#options' => $this->canvasComponentOptions(),
      '#default_value' => $entity->getCanvasComponentId(),
      '#required' => TRUE,
      '#description' => $this->t('SDC component config that the source maps to. List sourced from installed Canvas Component configs.'),
      '#empty_option' => $this->t('- Select -'),
    ];

    $form['field_mapping'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Field mapping'),
      '#default_value' => $this->renderKeyValueLines($entity->getFieldMapping()),
      '#description' => $this->t('One mapping per line: <code>&lt;source-field-id&gt;: &lt;canvas-prop-name&gt;</code>. Source field id is builder-specific (Cohesion: field UUID; Paragraphs: field name; LB: block field name).'),
      '#rows' => 8,
    ];

    $form['slot_mapping'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Slot mapping'),
      '#default_value' => $this->renderKeyValueLines($entity->getSlotMapping()),
      '#description' => $this->t('Cohesion dropzone UUID → Canvas slot name. One per line: <code>&lt;dropzone-uuid&gt;: &lt;slot-name&gt;</code>. Leave empty if the component has no nested children.'),
      '#rows' => 4,
    ];

    $form['prop_defaults'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Prop defaults'),
      '#default_value' => $this->renderKeyValueLines($entity->getPropDefaults()),
      '#description' => $this->t('Defaults for Canvas props that the source does not supply. One per line: <code>&lt;prop-name&gt;: &lt;default-value&gt;</code>. Values are stored as strings; the SDC interprets them.'),
      '#rows' => 4,
    ];

    $form['component_content_target_strategy'] = [
      '#type' => 'radios',
      '#title' => $this->t('component_content target strategy'),
      '#options' => [
        CanvasMigrationMappingInterface::STRATEGY_INLINE => $this->t('Inline — dereference into each host page (default, simplest post-migration data)'),
        CanvasMigrationMappingInterface::STRATEGY_PATTERN => $this->t('Pattern — create Canvas Pattern config entities (reusable, config-sync deployable, not editor-editable)'),
        CanvasMigrationMappingInterface::STRATEGY_CANVAS_PAGE => $this->t('canvas_page — create separate canvas_page entities (reusable, editor-editable, more entity rows)'),
      ],
      '#default_value' => $entity->getComponentContentTargetStrategy(),
      '#description' => $this->t('Only applies when the source is a Cohesion <code>component_content</code> rather than a <code>cohesion_layout</code>. Ignored for layout sources.'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * Pre-parses textarea-shaped fields BEFORE the parent's
   * copyFormValuesToEntity() runs. The CanvasMigrationMapping
   * entity declares `field_mapping`, `slot_mapping`, and
   * `prop_defaults` as typed `array` properties (PHP 8 typed
   * property promotion), so the parent's `$entity->set('field_mapping',
   * $string)` blows up with a TypeError when given the raw
   * textarea string. Mutating form_state's values here means the
   * entity only ever sees arrays.
   */
  protected function copyFormValuesToEntity(\Drupal\Core\Entity\EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    foreach (['field_mapping', 'slot_mapping', 'prop_defaults'] as $key) {
      $raw = $form_state->getValue($key);
      if (is_string($raw)) {
        $form_state->setValue($key, $this->parseKeyValueLines($raw));
      }
    }
    parent::copyFormValuesToEntity($entity, $form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved mapping %label.', ['%label' => $this->entity->label()]));
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

  /**
   * Renders a `key: value` array as one-per-line text for the textarea.
   *
   * @param array<string, mixed> $map
   */
  private function renderKeyValueLines(array $map): string {
    $lines = [];
    foreach ($map as $k => $v) {
      $lines[] = $k . ': ' . (is_scalar($v) ? (string) $v : json_encode($v));
    }
    return implode("\n", $lines);
  }

  /**
   * Parses one-per-line `key: value` text back into an array.
   *
   * Empty lines and lines without a colon are skipped silently —
   * tolerant of operator typos during edit.
   *
   * @return array<string, string>
   */
  private function parseKeyValueLines(string $text): array {
    $out = [];
    foreach (preg_split('/\r?\n/', trim($text)) ?: [] as $line) {
      $line = trim($line);
      if ($line === '' || !str_contains($line, ':')) {
        continue;
      }
      [$k, $v] = explode(':', $line, 2);
      $k = trim($k);
      $v = trim($v);
      if ($k !== '') {
        $out[$k] = $v;
      }
    }
    return $out;
  }

  /**
   * Returns installed Canvas Component config ids as select options.
   *
   * Caller uses this to populate the canvas_component_id select.
   * When Canvas isn't installed the list is empty and the form just
   * shows '- Select -' — operator can't save without a target, which
   * is the correct failure mode.
   *
   * @return array<string, string>
   */
  private function canvasComponentOptions(): array {
    if (!$this->etm->hasDefinition('component')) {
      return [];
    }
    $options = [];
    foreach ($this->etm->getStorage('component')->loadMultiple() as $id => $component) {
      $options[(string) $id] = (string) ($component->label() ?: $id);
    }
    asort($options);
    return $options;
  }

  /**
   * Builds the source_type_id form element, picking widget by builder.
   *
   * When source_builder=cohesion AND the cohesion_component entity
   * type is installed, render a select populated from the installed
   * components — operator picks rather than types a UUID-shaped id.
   * Other source builders fall back to a textfield until each one's
   * walker (and its corresponding id source) lands.
   *
   * The default value is honored across both widget shapes, so
   * switching source_builder + saving + reopening renders the right
   * widget without losing the value.
   *
   * @return array<string, mixed>
   */
  private function sourceTypeIdElement(string $sourceBuilder, string $currentValue): array {
    if (
      $sourceBuilder === CanvasMigrationMappingInterface::SOURCE_COHESION
      && $this->etm->hasDefinition('cohesion_component')
    ) {
      return [
        '#type' => 'select',
        '#title' => $this->t('Source Cohesion component'),
        '#options' => $this->cohesionComponentOptions(),
        '#default_value' => $currentValue,
        '#required' => TRUE,
        '#empty_option' => $this->t('- Select -'),
        '#description' => $this->t('Cohesion <code>cohesion_component</code> machine name. List sourced from installed components.'),
      ];
    }
    return [
      '#type' => 'textfield',
      '#title' => $this->t('Source type identifier'),
      '#default_value' => $currentValue,
      '#required' => TRUE,
      '#description' => $this->t('Builder-specific identifier. Cohesion: componentId machine name (e.g. <code>cpt_ect_hero</code>). Paragraphs: paragraph bundle. Layout Builder: layout plugin id or inline block bundle.'),
    ];
  }

  /**
   * Returns installed Cohesion component config ids as select options.
   *
   * Parallel to canvasComponentOptions(). Used when source_builder is
   * cohesion AND the Cohesion module is installed. Each Cohesion
   * component config has both a machine-name id and a human-readable
   * label; we key by id (the value the mapping stores) and label the
   * option for the operator.
   *
   * @return array<string, string>
   */
  private function cohesionComponentOptions(): array {
    if (!$this->etm->hasDefinition('cohesion_component')) {
      return [];
    }
    $options = [];
    foreach ($this->etm->getStorage('cohesion_component')->loadMultiple() as $id => $component) {
      $options[(string) $id] = (string) ($component->label() ?: $id);
    }
    asort($options);
    return $options;
  }

}
