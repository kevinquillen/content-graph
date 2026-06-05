<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Validates a generated component schema against Canvas's known
 * acceptance rules — the rules Canvas's `checkRequirements()`
 * path applies at config-import time on the destination site.
 *
 * Codified rather than runtime-checked because Canvas isn't a hard
 * dependency of this submodule. The constants here mirror Canvas's
 * own source (paths cited per constant); when Canvas drifts, this
 * file needs the same drift to stay in sync. Cited paths refer to
 * Canvas 1.x.
 *
 * Usage:
 *
 *   $errors = (new CanvasSchemaValidator())->validate($schema, 'sdc');
 *   if ($errors !== []) {
 *     throw new \DomainException(implode("\n", $errors));
 *   }
 *
 * Tests use this to assert every emitter run produces output that
 * would actually validate in Canvas — no more shipping bad config
 * to operators.
 */
final readonly class CanvasSchemaValidator {

  /**
   * String `format:` values Canvas's JsonSchemaInterpreter accepts.
   *
   * Sourced verbatim from
   * docroot/modules/contrib/canvas/src/JsonSchemaInterpreter/JsonSchemaStringFormat.php
   * (PHP backed enum). Canvas throws `ValueError: "<value>" is not
   * a valid backing value` on import for any format outside this
   * set.
   */
  public const array ALLOWED_FORMATS = [
    'date-time', 'time', 'date', 'duration',
    'email', 'idn-email',
    'hostname', 'idn-hostname',
    'ipv4', 'ipv6',
    'uuid', 'uri', 'uri-reference', 'iri', 'iri-reference',
    'uri-template',
    'json-pointer', 'relative-json-pointer',
    'regex',
  ];

  /**
   * `x-formatting-context` allowed values per Canvas docs/shape-matching.md.
   */
  public const array ALLOWED_FORMATTING_CONTEXTS = ['inline', 'block'];

  /**
   * `contentMediaType` values verified in Canvas-shipping themes
   * (Mercury, Haven, Byte). Expandable if new ones are confirmed
   * via reference configs.
   */
  public const array ALLOWED_CONTENT_MEDIA_TYPES = [
    'text/html',
    'image/*',
  ];

  /**
   * Canvas-foreign annotations that don't belong in installable
   * config (Canvas ignores them; they're operator-facing prompts
   * that should live in REVIEW_NOTES.md instead).
   */
  public const array FORBIDDEN_ANNOTATIONS = [
    '#requires_review', '#wysiwyg', '#requiresReview',
  ];

  /**
   * Pattern Canvas `$ref` URIs follow. Verified via:
   *   grep -rho 'json-schema-definitions://canvas\.module/[a-z_-]*'
   *     docroot/modules/contrib/canvas
   * Across all observed refs: image, content-entity-reference,
   * video, textarea, heading, column-width, etc.
   */
  public const string KNOWN_REF_PATTERN = '@^json-schema-definitions://canvas\.module/[a-z][a-z0-9_-]*$@';

  /**
   * Validates a complete component schema.
   *
   * @param array<string, mixed> $schema
   *   Decoded YAML — for SDC, the contents of `.component.yml`;
   *   for Code Component, the contents of
   *   `canvas.js_component.*.yml`.
   * @param string $context
   *   `sdc` (default) or `code`. Selects context-specific structure
   *   checks (SDC requires `$schema` URL; Code Component requires
   *   `machineName` etc.).
   *
   * @return list<string>
   *   List of one-line error messages. Empty result = schema valid
   *   per the rules this validator knows about.
   */
  public function validate(array $schema, string $context = 'sdc'): array {
    $errors = [];
    if ($context === 'sdc') {
      $this->validateSdcStructure($schema, $errors);
    }
    elseif ($context === 'code') {
      $this->validateCodeStructure($schema, $errors);
    }
    else {
      $errors[] = "Unknown validation context `$context` (expected `sdc` or `code`).";
    }
    return $errors;
  }

  /**
   * @param array<string, mixed> $schema
   * @param list<string> $errors
   */
  private function validateSdcStructure(array $schema, array &$errors): void {
    if (!isset($schema['$schema']) || !is_string($schema['$schema'])) {
      $errors[] = 'SDC root must include `$schema` URL (Drupal core SDC reader validates against it).';
    }
    if (!isset($schema['name']) || !is_string($schema['name'])) {
      $errors[] = 'SDC root must include `name` (string).';
    }

    $props = $schema['props'] ?? NULL;
    if (!is_array($props)) {
      $errors[] = 'SDC root must include `props` (object).';
      return;
    }
    if (($props['type'] ?? NULL) !== 'object') {
      $errors[] = 'SDC `props.type` must be `object`.';
    }

    $properties = $props['properties'] ?? [];
    if (!is_array($properties)) {
      $errors[] = 'SDC `props.properties` must be a map.';
      $properties = [];
    }

    // Per SDC spec (Drupal.org annotated example):
    // empty `properties` requires `additionalProperties: false`.
    if ($properties === []) {
      $additional = $props['additionalProperties'] ?? NULL;
      if ($additional !== FALSE) {
        $errors[] = 'SDC with empty `properties` must set `additionalProperties: false` (SDC spec requires it).';
      }
    }

    foreach ($properties as $propName => $propSchema) {
      if (!is_array($propSchema)) {
        $errors[] = "SDC prop `$propName` must be an object schema.";
        continue;
      }
      $this->validatePropSchema($propSchema, "props.properties.$propName", $errors);
    }

    $required = $props['required'] ?? [];
    if (is_array($required)) {
      foreach ($required as $reqName) {
        if (!is_string($reqName)) {
          continue;
        }
        $propSchema = $properties[$reqName] ?? NULL;
        if (!is_array($propSchema)) {
          $errors[] = "Required prop `$reqName` is declared but no matching properties entry exists.";
          continue;
        }
        $examples = $propSchema['examples'] ?? NULL;
        if (!is_array($examples) || $examples === []) {
          $errors[] = "Required prop `$reqName` must have non-empty `examples` (Canvas validation rejects required props without examples).";
        }
      }
    }

    if (isset($schema['slots']) && is_array($schema['slots'])) {
      foreach ($schema['slots'] as $slotName => $slotSchema) {
        if (!is_array($slotSchema)) {
          $errors[] = "Slot `$slotName` schema must be an object.";
        }
      }
    }
  }

  /**
   * @param array<string, mixed> $schema
   * @param list<string> $errors
   */
  private function validateCodeStructure(array $schema, array &$errors): void {
    foreach (['machineName', 'name'] as $required) {
      if (!isset($schema[$required])) {
        $errors[] = "Code Component config must include `$required`.";
      }
    }

    $props = $schema['props'] ?? [];
    if (!is_array($props) && !($props instanceof \stdClass)) {
      $errors[] = 'Code Component `props` must be a map (or empty map `{}` when no props).';
    }
    elseif (is_array($props)) {
      foreach ($props as $propName => $propSchema) {
        if (!is_array($propSchema)) {
          $errors[] = "Code Component prop `$propName` schema must be an object.";
          continue;
        }
        $this->validatePropSchema($propSchema, "props.$propName", $errors);
      }
    }

    $required = $schema['required'] ?? [];
    if (is_array($required)) {
      foreach ($required as $reqName) {
        if (!is_string($reqName)) {
          continue;
        }
        $propSchema = is_array($props) ? ($props[$reqName] ?? NULL) : NULL;
        if (!is_array($propSchema)) {
          $errors[] = "Required prop `$reqName` is declared but no matching props entry exists.";
          continue;
        }
        $examples = $propSchema['examples'] ?? NULL;
        if (!is_array($examples) || $examples === []) {
          $errors[] = "Required prop `$reqName` must have non-empty `examples` (Canvas validation rejects required props without examples).";
        }
      }
    }
  }

  /**
   * Validates one prop's schema fragment.
   *
   * @param array<string, mixed> $schema
   * @param list<string> $errors
   */
  private function validatePropSchema(array $schema, string $path, array &$errors): void {
    foreach (self::FORBIDDEN_ANNOTATIONS as $annotation) {
      if (array_key_exists($annotation, $schema)) {
        $errors[] = "$path: schema must not contain `$annotation` — Canvas ignores it. Move to REVIEW_NOTES.md.";
      }
    }

    if (isset($schema['required'])) {
      $errors[] = "$path: per-prop `required` is invalid; declare in the parent `required: []` array instead.";
    }

    if (isset($schema['format']) && is_string($schema['format'])) {
      if (!in_array($schema['format'], self::ALLOWED_FORMATS, TRUE)) {
        $errors[] = sprintf(
          '%s: `format: %s` is not in Canvas\'s JsonSchemaStringFormat enum. Allowed: %s.',
          $path,
          $schema['format'],
          implode(', ', self::ALLOWED_FORMATS),
        );
      }
    }

    if (isset($schema['x-formatting-context']) && is_string($schema['x-formatting-context'])) {
      if (!in_array($schema['x-formatting-context'], self::ALLOWED_FORMATTING_CONTEXTS, TRUE)) {
        $errors[] = sprintf(
          '%s: `x-formatting-context: %s` must be one of: %s.',
          $path,
          $schema['x-formatting-context'],
          implode(', ', self::ALLOWED_FORMATTING_CONTEXTS),
        );
      }
    }

    if (isset($schema['contentMediaType']) && is_string($schema['contentMediaType'])) {
      if (!in_array($schema['contentMediaType'], self::ALLOWED_CONTENT_MEDIA_TYPES, TRUE)) {
        $errors[] = sprintf(
          '%s: `contentMediaType: %s` not in known set: %s.',
          $path,
          $schema['contentMediaType'],
          implode(', ', self::ALLOWED_CONTENT_MEDIA_TYPES),
        );
      }
    }

    if (isset($schema['$ref']) && is_string($schema['$ref'])) {
      if (!preg_match(self::KNOWN_REF_PATTERN, $schema['$ref'])) {
        $errors[] = sprintf(
          '%s: `$ref: %s` doesn\'t match Canvas\'s expected pattern (`%s`).',
          $path,
          $schema['$ref'],
          self::KNOWN_REF_PATTERN,
        );
      }
    }

    if (isset($schema['meta:enum']) && is_array($schema['meta:enum'])) {
      foreach (array_keys($schema['meta:enum']) as $key) {
        $stringKey = (string) $key;
        if (!$this->isValidConfigMapKey($stringKey)) {
          $errors[] = sprintf(
            '%s: meta:enum key `%s` violates Drupal config storage rules (must be identifier-style or numeric-with-separators).',
            $path,
            $stringKey,
          );
        }
      }
    }

    // Canvas's JavaScriptComponent::checkPropMetaEnumKeys() rejects
    // any prop whose `enum` contains values without a matching
    // `meta:enum` entry. The whole code component then fails
    // checkRequirements() and gets silently filtered out of
    // Canvas's library palette — and props on that component fall
    // back to plain inputs in the editor (e.g. WYSIWYG-marked
    // props lose CKEditor). Catching this here lets tests fail
    // loudly instead of waiting for runtime symptoms.
    if (isset($schema['enum'], $schema['meta:enum'])
      && is_array($schema['enum'])
      && is_array($schema['meta:enum'])
    ) {
      $expected = array_map(
        static fn (mixed $v): string => str_replace('.', '_', (string) $v),
        $schema['enum'],
      );
      $missing = array_diff($expected, array_map('strval', array_keys($schema['meta:enum'])));
      if ($missing !== []) {
        $errors[] = sprintf(
          '%s: enum values without matching meta:enum keys: `%s`. Canvas\'s checkPropMetaEnumKeys() will reject the component and exclude it from the library palette. Drop these values from `enum` (they likely violate Drupal config map-key rules — empty strings, dots, leading-digit-with-letter).',
          $path,
          implode(', ', $missing),
        );
      }
    }

    // URL-format examples can't be `#` (Canvas rejects on validation).
    if (
      isset($schema['format'])
      && in_array($schema['format'], ['uri', 'uri-reference', 'iri', 'iri-reference'], TRUE)
      && isset($schema['examples']) && is_array($schema['examples'])
    ) {
      foreach ($schema['examples'] as $i => $example) {
        if (is_string($example) && $example === '#') {
          $errors[] = "$path: URL example at index $i is `#` — Canvas rejects this. Use a valid path like `/` or `/example`.";
        }
      }
    }
  }

  /**
   * Mirrors `PropTranslator::isUnsafeMapKey()` — kept here so the
   * validator is independent of the translator class. Both
   * encode the same Drupal-config-map-key rules.
   */
  private function isValidConfigMapKey(string $value): bool {
    if ($value === '') {
      return FALSE;
    }
    return preg_match(
      '/^(?:[a-zA-Z][a-zA-Z0-9_\-]*|[0-9][0-9_:\-]*)$/',
      $value,
    ) === 1;
  }

}
