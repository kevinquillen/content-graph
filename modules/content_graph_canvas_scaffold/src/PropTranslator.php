<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * v1 prop translator — hardcoded switch on Cohesion form-field uid.
 *
 * Produces Canvas-installable schemas: no `#requires_review` keys, no
 * `#wysiwyg` markers, no per-prop `required: true` (the parent
 * `required: []` array is the canonical place — emitters build it
 * from `NormalizedField::required`). Operator-facing prompts are
 * carried via `PropTranslation::reviewNote` and aggregated into a
 * separate REVIEW_NOTES.md at the output directory root.
 *
 * Examples are always populated. The Canvas compatibility report
 * found Canvas validation rejecting required props without examples;
 * defaulting to type-appropriate placeholders here removes that
 * failure mode for every prop, not just required ones.
 *
 * URL-shaped examples use `/` rather than `#` — Canvas rejects `#`
 * as a uri-reference example value.
 *
 * Empty `enum: []` is never emitted. Either the enum has at least
 * one value (extracted from Cohesion's options) or the enum key is
 * omitted entirely and a review note flags the prop.
 *
 * When Phase 1.5b lands, each branch of the switch extracts to a
 * `ComponentPropMapper` plugin without changing the public interface.
 */
final readonly class PropTranslator implements PropTranslatorInterface {

  public function translate(NormalizedField $field, string $target = self::TARGET_SDC): PropTranslation {
    return match ($field->formFieldUid) {
      'form-input' => $this->stringProp($field),
      'form-textarea' => $this->stringProp($field),
      'form-wysiwyg' => $this->wysiwygProp($field),
      'form-select' => $this->selectProp($field),
      'form-image' => $this->imageProp($field, $target),
      'form-link' => $this->linkProp($field),
      'form-checkbox-toggle' => $this->booleanProp($field),
      'form-colorpicker' => $this->colorProp($field),
      'form-range-slider' => $this->numberProp($field),
      'form-entity-browser' => $this->entityReferenceProp($field),
      'form-entity-reference' => $this->entityReferenceProp($field),
      'form-field-repeater' => $this->arrayProp($field),
      'form-input-hidden' => $this->stringProp($field),
      'form-youtube-embed' => $this->urlStringProp($field),
      'form-video-embed' => $this->urlStringProp($field),
      default => $this->placeholder($field),
    };
  }

  /**
   * Returns an example string sized for the field's title.
   */
  private function exampleStringFor(NormalizedField $field): string {
    return 'Example ' . strtolower($field->title);
  }

  private function stringProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'string',
      'title' => $field->title,
      'examples' => [$this->exampleStringFor($field)],
    ]);
  }

  /**
   * WYSIWYG props are still strings; the schema doesn't carry a
   * Canvas-recognized "rich text" signal. Operators / themers decide
   * how to render — typically `{{ value|raw }}` in Twig with the
   * appropriate text format applied at the Canvas level. Review note
   * surfaces this so the operator can act.
   */
  private function wysiwygProp(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: [
        'type' => 'string',
        'title' => $field->title,
        'examples' => ['<p>' . $this->exampleStringFor($field) . '</p>'],
      ],
      reviewNote: sprintf(
        'Prop `%s` (form-wysiwyg): scaffolded as plain string. To render as rich text, configure your Canvas text format and reference it from the theme/SDC twig.',
        $field->sanitizedPropName(),
      ),
    );
  }

  /**
   * Select with extracted options → enum + meta:enum.
   * Select with no options → string (no enum) + review note.
   */
  private function selectProp(NormalizedField $field): PropTranslation {
    $rawOptions = is_array($field->settings['options'] ?? NULL) ? $field->settings['options'] : [];
    $enum = [];
    $labels = [];
    foreach ($rawOptions as $option) {
      if (!is_array($option) || !array_key_exists('value', $option)) {
        continue;
      }
      $value = is_scalar($option['value']) ? (string) $option['value'] : '';
      $enum[] = $value;
      if (isset($option['label']) && is_scalar($option['label'])) {
        $labels[$value] = (string) $option['label'];
      }
    }

    if ($enum === []) {
      return new PropTranslation(
        schema: [
          'type' => 'string',
          'title' => $field->title,
          'examples' => [$this->exampleStringFor($field)],
        ],
        reviewNote: sprintf(
          'Prop `%s` (form-select): no options extracted from Cohesion config — provide the allowed values manually or omit if free-form.',
          $field->sanitizedPropName(),
        ),
      );
    }

    $schema = [
      'type' => 'string',
      'title' => $field->title,
      'enum' => $enum,
      'examples' => [$enum[0]],
    ];
    if ($labels !== []) {
      $schema['meta:enum'] = $labels;
    }
    return new PropTranslation($schema);
  }

  /**
   * Image props use Canvas's documented $ref for Code Components; for
   * SDC, a concrete properties shape with src/alt/width/height. Both
   * variants carry a populated example so Canvas validation passes.
   */
  private function imageProp(NormalizedField $field, string $target): PropTranslation {
    $example = [
      'src' => '/core/misc/druplicon.png',
      'alt' => 'Example image',
      'width' => 88,
      'height' => 100,
    ];
    if ($target === self::TARGET_CODE) {
      return new PropTranslation([
        'type' => 'object',
        'title' => $field->title,
        '$ref' => 'json-schema-definitions://canvas.module/image',
        'examples' => [$example],
      ]);
    }
    return new PropTranslation([
      'type' => 'object',
      'title' => $field->title,
      'properties' => [
        'src' => ['type' => 'string', 'format' => 'uri-reference'],
        'alt' => ['type' => 'string'],
        'width' => ['type' => 'integer'],
        'height' => ['type' => 'integer'],
      ],
      'examples' => [$example],
    ]);
  }

  /**
   * Link props use a concrete object with url + title across both
   * targets. The migration runner maps source-field → one target prop
   * cleanly; flattening to scalar link_url + link_text would split
   * one source field into two target props, which the v1 mapping
   * registry doesn't model.
   */
  private function linkProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'object',
      'title' => $field->title,
      'properties' => [
        'url' => ['type' => 'string', 'format' => 'uri-reference'],
        'title' => ['type' => 'string'],
      ],
      'examples' => [
        ['url' => '/', 'title' => $this->exampleStringFor($field)],
      ],
    ]);
  }

  private function booleanProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'boolean',
      'title' => $field->title,
      'examples' => [FALSE],
    ]);
  }

  private function colorProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'string',
      'title' => $field->title,
      'examples' => ['#000000'],
    ]);
  }

  private function numberProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'number',
      'title' => $field->title,
      'examples' => [0],
    ]);
  }

  private function entityReferenceProp(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: [
        'type' => 'integer',
        'title' => $field->title,
        'examples' => [1],
      ],
      reviewNote: sprintf(
        'Prop `%s` (%s): scaffolded as a plain integer (entity id). If your component needs the full referenced entity, update the schema to use the Canvas entity-reference shape your theme/SDC expects.',
        $field->sanitizedPropName(),
        $field->formFieldUid,
      ),
    );
  }

  private function arrayProp(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: [
        'type' => 'array',
        'title' => $field->title,
        'items' => ['type' => 'string'],
        'examples' => [[$this->exampleStringFor($field)]],
      ],
      reviewNote: sprintf(
        'Prop `%s` (form-field-repeater): items default to string; specify items.properties if your repeater holds compound values.',
        $field->sanitizedPropName(),
      ),
    );
  }

  private function urlStringProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'string',
      'format' => 'uri-reference',
      'title' => $field->title,
      'examples' => ['/'],
    ]);
  }

  private function placeholder(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: [
        'type' => 'string',
        'title' => $field->title,
        'examples' => [$this->exampleStringFor($field)],
      ],
      reviewNote: sprintf(
        'Prop `%s`: unrecognized Cohesion form element `%s`; defaulted to string. Adjust schema if your theme/SDC expects a different shape.',
        $field->sanitizedPropName(),
        $field->formFieldUid,
      ),
    );
  }

}
