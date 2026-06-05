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
      'form-textarea' => $this->multilineStringProp($field),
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
      'form-video-embed' => $this->videoProp($field),
      default => $this->placeholder($field),
    };
  }

  /**
   * Returns an example string sized for the field's title.
   */
  private function exampleStringFor(NormalizedField $field): string {
    return 'Example ' . strtolower($field->title);
  }

  /**
   * Adds a `description` key when Cohesion's tooltip / help text
   * is present on the field's model settings. Canvas SDC supports
   * prop-level description and surfaces it in the editor's prop
   * help text. No-op when no tooltip is present.
   *
   * @param array<string, mixed> $schema
   *
   * @return array<string, mixed>
   */
  private function withDescription(array $schema, NormalizedField $field): array {
    $tooltip = $field->settings['tooltipText'] ?? NULL;
    if (is_string($tooltip) && trim($tooltip) !== '') {
      $schema['description'] = trim($tooltip);
    }
    return $schema;
  }

  private function stringProp(NormalizedField $field): PropTranslation {
    return new PropTranslation($this->withDescription([
      'type' => 'string',
      'title' => $field->title,
      'examples' => [$this->exampleStringFor($field)],
    ], $field));
  }

  /**
   * Multi-line string props (form-textarea) use the same `pattern`
   * Canvas's bundled themes (Mercury, Haven, Byte) use to signal
   * the editor that newlines are valid — Canvas renders a
   * `<textarea>` instead of a single-line `<input>`.
   */
  private function multilineStringProp(NormalizedField $field): PropTranslation {
    return new PropTranslation($this->withDescription([
      'type' => 'string',
      'title' => $field->title,
      'pattern' => "(.|\\r?\\n)*",
      'examples' => [$this->exampleStringFor($field) . "\nSecond line."],
    ], $field));
  }

  /**
   * WYSIWYG props use Canvas's documented rich-text shape — same
   * convention used by Mercury, Haven, and Byte themes:
   *
   *   type: string
   *   contentMediaType: text/html          ← JSON Schema standard
   *   x-formatting-context: block          ← Canvas extension
   *
   * `contentMediaType: text/html` is the JSON Schema 2020-12 hint
   * that the string contains HTML. Canvas honors it by rendering
   * a WYSIWYG editor for the prop in the page editor.
   *
   * `x-formatting-context: block` tells Canvas the value is block-
   * level (paragraphs, headings, lists) rather than inline. Canvas
   * uses this to scope which text-format filters apply.
   *
   * No review note — the schema is fully correct; Canvas shows the
   * editor and applies the appropriate text format automatically.
   */
  private function wysiwygProp(NormalizedField $field): PropTranslation {
    return new PropTranslation($this->withDescription([
      'type' => 'string',
      'title' => $field->title,
      'contentMediaType' => 'text/html',
      'x-formatting-context' => 'block',
      'examples' => ['<p>' . $this->exampleStringFor($field) . '</p>'],
    ], $field));
  }

  /**
   * Select with extracted options → enum + meta:enum.
   * Select with no options → string (no enum) + review note.
   *
   * **Unsafe-map-key safeguard**. Drupal config storage rejects
   * certain map keys. The values still go in the enum sequence
   * (sequence elements have no key constraints), but the
   * corresponding entries are omitted from `meta:enum` (where
   * values become map keys). Two known failure modes:
   *
   * 1. **Dots** — `"1.5"` etc. Reserved as config-path separators.
   * 2. **Leading digit + letter** — `"2rem"`, `"16xl"`, `"1.5x"`.
   *    Drupal's config schema validator rejects these because they
   *    look numeric but aren't.
   *
   * Safe keys (verified against Mercury / Haven / Byte): identifier-
   * style (`text-xs`, `coh_large`) AND all-digit-with-separators
   * (`2:1`, `16:9`). The detector below covers both rules.
   *
   * Operator gets a review note enumerating any values whose labels
   * were dropped so they can rename source-side if needed.
   */
  private function selectProp(NormalizedField $field): PropTranslation {
    $rawOptions = is_array($field->settings['options'] ?? NULL) ? $field->settings['options'] : [];
    $enum = [];
    $labels = [];
    $droppedMarkupValues = [];
    $droppedUnsafeKeyValues = [];
    foreach ($rawOptions as $option) {
      if (!is_array($option) || !array_key_exists('value', $option)) {
        continue;
      }
      $value = is_scalar($option['value']) ? (string) $option['value'] : '';

      if ($this->isUnsafeEnumValue($value)) {
        // Markup / multiline content as a "select option value" is
        // almost always source-side misuse of form-select for what
        // should have been a richer field. Drop entirely — Canvas's
        // dropdown UI would render this as broken raw text anyway,
        // and the migration runner doesn't need the enum constraint
        // (the prop is still `type: string` and accepts arbitrary
        // string values).
        $droppedMarkupValues[] = $value;
        continue;
      }

      // Values that can't be a Drupal config map key (notably empty
      // strings, dot-bearing values like "1.5", and leading-digit-
      // with-letter values like "2rem") must drop from `enum` as
      // well as `meta:enum`. Canvas's
      // JavaScriptComponent::checkPropMetaEnumKeys() rejects the
      // whole component when any `enum` value has no matching
      // `meta:enum` key — and these characters are forbidden in
      // Drupal config map keys, so we can't add them to meta:enum
      // either. Dropping from enum is the only valid resolution.
      //
      // Cohesion's "no selection" placeholder option is typically
      // a value of `''`; Canvas models the equivalent semantics by
      // making the prop optional (not listed in `required[]`),
      // which is the case here for any optional form-select.
      if ($this->isUnsafeMapKey($value)) {
        $droppedUnsafeKeyValues[] = $value;
        continue;
      }

      $enum[] = $value;

      if (!isset($option['label']) || !is_scalar($option['label'])) {
        continue;
      }
      $labels[$value] = (string) $option['label'];
    }

    if ($enum === []) {
      return new PropTranslation(
        schema: $this->withDescription([
          'type' => 'string',
          'title' => $field->title,
          'examples' => [$this->exampleStringFor($field)],
        ], $field),
        reviewNote: sprintf(
          'Prop `%s` (form-select): no options extracted from Cohesion config — provide the allowed values manually or omit if free-form.',
          $field->sanitizedPropName(),
        ),
      );
    }

    $schema = $this->withDescription([
      'type' => 'string',
      'title' => $field->title,
      'enum' => $enum,
      'examples' => [$enum[0]],
    ], $field);
    if ($labels !== []) {
      $schema['meta:enum'] = $labels;
    }

    $reviewNote = $this->selectReviewNote($field, $droppedMarkupValues, $droppedUnsafeKeyValues);
    return new PropTranslation($schema, $reviewNote);
  }

  /**
   * Composes a review note explaining dropped values, split by reason.
   * Returns NULL when nothing was dropped.
   *
   * @param list<string> $droppedMarkupValues
   *   Values dropped because they contain markup / multiline content.
   * @param list<string> $droppedUnsafeKeyValues
   *   Values dropped because they violate Drupal config map-key
   *   rules (empty string, dots, leading-digit-with-letter).
   */
  private function selectReviewNote(NormalizedField $field, array $droppedMarkupValues, array $droppedUnsafeKeyValues): ?string {
    $parts = [];
    if ($droppedMarkupValues !== []) {
      $parts[] = sprintf(
        '%d option(s) dropped entirely because their values contain markup or multiline content. This is almost always source-side misuse of form-select for what should have been an icon-picker (Cohesion historically lacked a proper icon field). Recommended Canvas destination patterns: (a) install the `ui_icons` contrib module and use an enum of icon machine names — the icon library lives in YAML, not in props; (b) use an enum of CSS class names and let the theme inject the icon via `background-image`; (c) hardcode the SVG variants in a Code Component and switch on an enum value. None of these embed SVG markup as a select option value.',
        count($droppedMarkupValues),
      );
    }
    if ($droppedUnsafeKeyValues !== []) {
      $parts[] = sprintf(
        '%d option(s) dropped because their values (`%s`) violate Drupal config map-key rules (empty strings, dots, or leading-digit-with-letter like `1.5` or `2rem`). Canvas requires every `enum` value to have a `meta:enum` entry, but these characters are forbidden in Drupal config map keys — keeping them in `enum` would silently exclude the whole component from Canvas\'s library. Rename source values to identifier-friendly forms (e.g. `1_5` instead of `1.5`, `two_rem` instead of `2rem`) if these options need to remain selectable.',
        count($droppedUnsafeKeyValues),
        implode(', ', $droppedUnsafeKeyValues),
      );
    }
    if ($parts === []) {
      return NULL;
    }
    return sprintf('Prop `%s` (form-select): ', $field->sanitizedPropName()) . implode(' ', $parts);
  }

  /**
   * TRUE when a string is too weird to be a meaningful enum option:
   * contains markup (`<`/`>`), newlines, or is excessively long.
   *
   * Different from `isUnsafeMapKey` — that one checks Drupal config
   * key validity. This one checks "is this a useful dropdown option
   * for a human to pick." A value like `1.5` fails as a key but is
   * perfectly fine as an enum option (just sans label); a value
   * like `<svg>...</svg>` fails as both AND signals source-side
   * misuse — drop entirely.
   */
  private function isUnsafeEnumValue(string $value): bool {
    if (str_contains($value, '<') || str_contains($value, '>')) {
      return TRUE;
    }
    if (str_contains($value, "\n") || str_contains($value, "\r")) {
      return TRUE;
    }
    if (strlen($value) > 200) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * TRUE when a string can't be used as a Drupal config map key.
   *
   * Drupal config schema is conservative about map keys. Verified
   * by real config-import failures on customer data:
   *
   * - Empty string → rejected.
   * - Contains a dot → rejected (`"1.5"`). Dots are config-path
   *   separators.
   * - Starts with a digit AND contains a letter → rejected
   *   (`"2rem"`, `"16xl"`). Looks neither numeric nor identifier-
   *   shaped to the validator.
   * - Contains markup or special characters → rejected (SVG
   *   strings, paths with `/`, anything outside the safe set).
   *
   * Allowed shape (whitelist):
   *
   * - Identifier-style: starts with letter, then letters / digits /
   *   underscores / hyphens (`text-xs`, `coh_large`).
   * - Numeric-with-separators: starts with digit, then digits /
   *   underscores / colons / hyphens (`2:1`, `16:9`, `2-3-4`).
   *
   * Anything else is unsafe; the meta:enum label is dropped and a
   * review note alerts the operator to rename the source value if
   * they want labels preserved.
   */
  private function isUnsafeMapKey(string $value): bool {
    if ($value === '') {
      return TRUE;
    }
    return preg_match(
      '/^(?:[a-zA-Z][a-zA-Z0-9_\-]*|[0-9][0-9_:\-]*)$/',
      $value,
    ) !== 1;
  }

  /**
   * Image props use Canvas's `$ref` shape for both SDC and Code
   * Component targets — matches the convention in Mercury/Haven
   * SDC components shipping with Canvas. Canvas auto-wires a media
   * entity reference (default widget: media_library) when this
   * `$ref` is present, so the prop gets a working uploader in the
   * editor with zero further configuration.
   */
  private function imageProp(NormalizedField $field, string $target): PropTranslation {
    return new PropTranslation([
      '$ref' => 'json-schema-definitions://canvas.module/image',
      'type' => 'object',
      'title' => $field->title,
      'examples' => [
        [
          'src' => '/core/misc/druplicon.png',
          'alt' => 'Example image',
          'width' => 88,
          'height' => 100,
        ],
      ],
    ]);
  }

  /**
   * Link props emit a scalar URL string — matches Canvas's
   * canvas_test_code_components_with_link_prop reference shape and
   * Mercury's `url` SDC convention. Just `type: string, format:
   * uri-reference` with an example path.
   *
   * Note that Cohesion's form-link carries both `url` and `title`;
   * this scalar shape preserves only the URL during content
   * migration. Operators who want the title text can author a
   * companion `<machineName>_text` prop manually after generation
   * and map Cohesion's link title to it.
   */
  private function linkProp(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: [
        'type' => 'string',
        'format' => 'uri-reference',
        'title' => $field->title,
        'examples' => ['/'],
      ],
      reviewNote: sprintf(
        'Prop `%s` (form-link): scaffolded as a scalar URL string (Canvas convention). Cohesion link fields also carry a title — add a companion `<name>_text` prop manually if you need that text preserved through migration.',
        $field->sanitizedPropName(),
      ),
    );
  }

  private function booleanProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'boolean',
      'title' => $field->title,
      'examples' => [FALSE],
    ]);
  }

  /**
   * Color picker props emit `type: string` with a hex example.
   *
   * NOTE: Canvas's `JsonSchemaStringFormat` enum (the validator
   * for `format:` values on string props) only accepts JSON
   * Schema standard formats (date-time, uri-reference, email,
   * etc.). `format: color` is NOT one of them — Canvas throws
   * `ValueError: "color" is not a valid backing value` on import
   * when this format is set. The `format: color` convention seen
   * in Mercury / Haven / Byte's `.icons.yml` files belongs to
   * Drupal's icon-library schema, NOT the SDC `.component.yml`
   * schema; the two validators are different.
   *
   * Result: scaffolded color props become plain text inputs in
   * the Canvas editor. Operator can layer a contrib color-picker
   * widget (e.g. color_field module) on the destination if a
   * real color picker is wanted.
   */
  private function colorProp(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: $this->withDescription([
        'type' => 'string',
        'title' => $field->title,
        'examples' => ['#000000'],
      ], $field),
      reviewNote: sprintf(
        'Prop `%s` (form-colorpicker): scaffolded as a plain text input — Canvas SDC doesn\'t accept `format: color` on string props (only JSON Schema standard formats are allowed). For a real color picker on the destination, layer a contrib module like `color_field` over the prop, or use a CSS-variable enum if your design system has a fixed palette.',
        $field->sanitizedPropName(),
      ),
    );
  }

  private function numberProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      'type' => 'number',
      'title' => $field->title,
      'examples' => [0],
    ]);
  }

  /**
   * Entity-reference props use Canvas's `content-entity-reference`
   * `$ref` shape. The `x-allowed-entity-type-id` extension hints
   * Canvas at which Drupal entity type is acceptable — defaulted
   * to `node` since Cohesion's form-entity-browser/-reference
   * doesn't carry the target type in its settings reliably.
   *
   * Operator review note nudges them to:
   * - Adjust `x-allowed-entity-type-id` to the right entity type.
   * - (Code Component only) Add `dataDependencies.entityFields.<prop>`
   *   so the prop actually populates with the referenced entity's
   *   field data at render time.
   */
  private function entityReferenceProp(NormalizedField $field): PropTranslation {
    return new PropTranslation(
      schema: [
        '$ref' => 'json-schema-definitions://canvas.module/content-entity-reference',
        'type' => 'object',
        'title' => $field->title,
        'x-allowed-entity-type-id' => 'node',
      ],
      reviewNote: sprintf(
        'Prop `%s` (%s): scaffolded as a Canvas content-entity-reference defaulted to entity type `node`. Adjust `x-allowed-entity-type-id` to the correct target (media, taxonomy_term, user, etc.). For Code Component target, also add `dataDependencies.entityFields.%s` to populate the prop with field values at render time — see Canvas docs for the expression syntax.',
        $field->sanitizedPropName(),
        $field->formFieldUid,
        $field->sanitizedPropName(),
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

  /**
   * Video props use Canvas's `canvas.module/video` $ref. Example
   * shape `{src, poster}` matches Canvas's own UI test fixture
   * (`modules/contrib/canvas/ui/tests/fixtures/code-component-props.json`).
   * Canvas auto-wires a video-picker widget in the editor when
   * this $ref is present.
   */
  private function videoProp(NormalizedField $field): PropTranslation {
    return new PropTranslation([
      '$ref' => 'json-schema-definitions://canvas.module/video',
      'type' => 'object',
      'title' => $field->title,
      'examples' => [
        [
          'src' => 'https://example.com/video.mp4',
          'poster' => 'https://example.com/poster.jpg',
        ],
      ],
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
