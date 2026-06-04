<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Scaffold;

/**
 * v1 prop translator — hardcoded switch on Cohesion form-field uid.
 *
 * Covers the ~10 form-field types observed at 95%+ of real customer
 * Cohesion components. Unknown types fall back to a placeholder
 * string prop with `'#requires_review' => true` so the operator
 * sees the field rather than silently losing it.
 *
 * When Phase 1.5b's plugin manager lands, each branch of the switch
 * extracts to a `ComponentPropMapper` plugin without changing this
 * interface or the output shape. The translator itself becomes a
 * plugin-delegating thin wrapper.
 *
 * Output shapes follow JSON Schema conventions (compatible with
 * both SDC's `.component.yml` schema and js_component's `props`
 * dict). Type-specific options the operator typically refines:
 *
 * - `form-select` emits an empty `enum: []` for the operator to
 *   fill (extracting Cohesion's option lists is type-dependent
 *   and brittle; defer to plugin-aware extraction).
 * - `form-image` emits `type: object` with `'#requires_review'`
 *   because Drupal media reference shape varies by theme/SDC
 *   convention (often `target_id` + `alt`).
 * - `form-link` emits an object with url + title properties.
 * - Numerics use `integer` when the Cohesion settings suggest
 *   whole numbers, `number` otherwise.
 *
 * `#requires_review` is a custom annotation Canvas SDC ignores;
 * the operator greps for it in generated files to find prompts.
 */
final readonly class PropTranslator implements PropTranslatorInterface {

  public function translate(NormalizedField $field): array {
    return match ($field->formFieldUid) {
      'form-input' => $this->stringProp($field),
      'form-textarea' => $this->stringProp($field),
      'form-wysiwyg' => $this->wysiwygProp($field),
      'form-select' => $this->selectProp($field),
      'form-image' => $this->imageProp($field),
      'form-link' => $this->linkProp($field),
      'form-checkbox-toggle' => $this->booleanProp($field),
      'form-colorpicker' => $this->stringProp($field),
      'form-range-slider' => $this->numberProp($field),
      'form-entity-browser' => $this->entityReferenceProp($field),
      'form-entity-reference' => $this->entityReferenceProp($field),
      'form-field-repeater' => $this->arrayProp($field),
      'form-input-hidden' => $this->stringProp($field),
      'form-youtube-embed' => $this->stringProp($field),
      'form-video-embed' => $this->stringProp($field),
      default => $this->placeholder($field),
    };
  }

  /**
   * @return array<string, mixed>
   */
  private function stringProp(NormalizedField $field): array {
    $schema = [
      'type' => 'string',
      'title' => $field->title,
    ];
    if ($field->required) {
      $schema['required'] = TRUE;
    }
    if (is_string($field->defaultValue) && $field->defaultValue !== '') {
      $schema['default'] = $field->defaultValue;
    }
    return $schema;
  }

  /**
   * @return array<string, mixed>
   */
  private function wysiwygProp(NormalizedField $field): array {
    $schema = [
      'type' => 'string',
      'title' => $field->title,
    ];
    if ($field->required) {
      $schema['required'] = TRUE;
    }
    // Carry a hint that the themer should likely render this as
    // raw markup (e.g. {{ value|raw }}) and configure a text
    // format. Canvas SDC consumers commonly inspect this comment.
    $schema['#wysiwyg'] = TRUE;
    return $schema;
  }

  /**
   * @return array<string, mixed>
   */
  private function selectProp(NormalizedField $field): array {
    $schema = [
      'type' => 'string',
      'title' => $field->title,
    ];

    // Extract options from Cohesion's model[uuid].settings.options
    // — observed shape across all inspected projects:
    //   [{"label": "Human", "value": "machine"}, ...]
    // Empty / missing options array still surfaces as a review
    // prompt so the operator notices and fills it in.
    $rawOptions = is_array($field->settings['options'] ?? NULL) ? $field->settings['options'] : [];
    $enum = [];
    $labels = [];
    foreach ($rawOptions as $option) {
      if (!is_array($option)) {
        continue;
      }
      if (!array_key_exists('value', $option)) {
        continue;
      }
      $value = is_scalar($option['value']) ? (string) $option['value'] : '';
      $enum[] = $value;
      if (isset($option['label']) && is_scalar($option['label'])) {
        $labels[$value] = (string) $option['label'];
      }
    }

    if ($enum === []) {
      $schema['enum'] = [];
      $schema['#requires_review'] = 'fill enum with the Cohesion select options';
      return $schema;
    }

    $schema['enum'] = $enum;
    // meta:enum is the JSON Schema convention for human labels
    // paired with enum values. Canvas SDC and Code Components
    // both accept this annotation.
    if ($labels !== []) {
      $schema['meta:enum'] = $labels;
    }
    return $schema;
  }

  /**
   * @return array<string, mixed>
   */
  private function imageProp(NormalizedField $field): array {
    return [
      'type' => 'object',
      'title' => $field->title,
      '#requires_review' => 'pick the image prop shape your theme uses (e.g. {src, alt} or {target_id, alt})',
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function linkProp(NormalizedField $field): array {
    return [
      'type' => 'object',
      'title' => $field->title,
      'properties' => [
        'url' => ['type' => 'string', 'format' => 'iri-reference'],
        'title' => ['type' => 'string'],
      ],
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function booleanProp(NormalizedField $field): array {
    $schema = [
      'type' => 'boolean',
      'title' => $field->title,
    ];
    if (is_bool($field->defaultValue)) {
      $schema['default'] = $field->defaultValue;
    }
    return $schema;
  }

  /**
   * @return array<string, mixed>
   */
  private function numberProp(NormalizedField $field): array {
    // Cohesion range sliders are usually integer-ish, but we
    // default to number for safety. Operator narrows to integer
    // when reviewing.
    return [
      'type' => 'number',
      'title' => $field->title,
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function entityReferenceProp(NormalizedField $field): array {
    return [
      'type' => 'object',
      'title' => $field->title,
      '#requires_review' => 'specify target_type in your Canvas Component config (e.g. media or node)',
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function arrayProp(NormalizedField $field): array {
    return [
      'type' => 'array',
      'title' => $field->title,
      'items' => ['type' => 'object'],
      '#requires_review' => 'inner item shape varies by Cohesion repeater config; specify items.properties',
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function placeholder(NormalizedField $field): array {
    return [
      'type' => 'string',
      'title' => $field->title,
      '#requires_review' => sprintf(
        'unrecognized Cohesion form element "%s" — type defaulted to string',
        $field->formFieldUid,
      ),
    ];
  }

}
