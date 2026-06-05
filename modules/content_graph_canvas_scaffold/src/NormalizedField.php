<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * One Cohesion form-field, normalized for scaffolding purposes.
 *
 * Produced by `CohesionComponentSchemaReader::read()`. Carries
 * enough information for the `PropTranslator` to produce a Canvas
 * SDC prop schema fragment AND for the operator to recognize the
 * field in the generated mapping config.
 *
 * `machineName` is the gold field: operator-defined, used as the
 * Canvas SDC prop name after sanitization (kebab → snake).
 * Falls back to `field_<short-uuid>` when not set, with a
 * `requiresReview` flag so the operator notices and renames.
 *
 * `cohesionFieldUuid` is what the `CanvasMigrationMapping` config
 * uses as the source key in `field_mapping`. Stable across the
 * cohesion_component's lifetime; preserves cross-reference.
 *
 * `modelType` (from `model[<uuid>].settings.type`) is more specific
 * than `formFieldUid` and is what the translator switches on:
 * `cohFileBrowser`, `cohWysiwyg`, `cohSelect` etc. live here.
 * `formFieldUid` (`form-image`, `form-wysiwyg`, etc.) is kept
 * around as a fallback when `modelType` is absent.
 */
final readonly class NormalizedField {

  public function __construct(
    public string $cohesionFieldUuid,
    public string $machineName,
    public string $title,
    public string $formFieldUid,
    public ?string $modelType,
    public array $settings,
    public bool $required,
    public bool $translate,
    public mixed $defaultValue,
    public bool $requiresReview,
  ) {
  }

  /**
   * Prop key used in SDC `.component.yml` output. SDC convention is
   * snake_case (verified across canvas_test_sdc fixtures:
   * `text_limited`, `relative_link_limited`, `list_int_limited`,
   * etc.). Non-alphanumeric chars collapse to underscores; the
   * result gets a `cg_` prefix when it would otherwise start with
   * a digit or be empty (see `prefixIfNeeded()` for rationale).
   */
  public function sanitizedPropName(): string {
    $lower = strtolower($this->machineName);
    $underscored = preg_replace('/[^a-z0-9]+/', '_', $lower) ?? '';
    $trimmed = trim($underscored, '_');
    return self::prefixIfNeeded($trimmed, '_');
  }

  /**
   * Prop key used in Code Component (`canvas.js_component.*`) output.
   * MUST be `camelCase($this->title)` — that's what Canvas's editor
   * uses when re-serializing a saved code component
   * (`ui/src/features/code-editor/utils/utils.ts:20`,
   * `getPropMachineName(name) => camelCase(name)`).
   *
   * If we emit a different key, the first time an operator opens the
   * component in Canvas's code editor and saves, Canvas re-keys
   * everything to `camelCase(title)` — but the JSX still references
   * the original key, so prop values never flow through. The fix is
   * to pre-emit the camelCased title as the key so Canvas's
   * re-serialize is idempotent.
   *
   * Falls back to `sanitizedPropName()` (snake_case machine name)
   * only when the title is empty or sanitizes to empty.
   */
  public function codeComponentPropKey(): string {
    $camel = self::camelCase($this->title);
    if ($camel === '') {
      return $this->sanitizedPropName();
    }
    // No separator between `cg` and the camelCased rest — keeps the
    // identifier camelCase-consistent. `cg_5050` would visually
    // suggest snake_case and clash with Canvas's `getPropMachineName`
    // convention; `cg5050` is what `camelCase("cg 5050")` would
    // produce naturally.
    return self::prefixIfNeeded($camel, '');
  }

  /**
   * Mirrors lodash `camelCase()` — splits on non-alphanumeric
   * boundaries and inter-case transitions, lowercases the first
   * group, capitalizes subsequent groups. Examples:
   *   "WYSIWYG"           → "wysiwyg"
   *   "Spacing options"   → "spacingOptions"
   *   "Rich Text Field"   → "richTextField"
   *   "form-video-embed"  → "formVideoEmbed"
   *   "50/50 split"       → "5050Split"  (callers must prefix)
   */
  private static function camelCase(string $input): string {
    $normalized = preg_replace('/([a-z])([A-Z])/', '$1 $2', $input) ?? $input;
    $normalized = preg_replace('/[^a-zA-Z0-9]+/', ' ', $normalized) ?? '';
    $normalized = trim($normalized);
    if ($normalized === '') {
      return '';
    }
    $words = preg_split('/\s+/', $normalized) ?: [];
    $first = strtolower((string) array_shift($words));
    $rest = array_map(static fn (string $w): string => ucfirst(strtolower($w)), $words);
    return $first . implode('', $rest);
  }

  /**
   * Prepends `cg<separator>` when the input starts with a digit OR
   * is empty. Required because:
   *
   * - Canvas's `machineName` constraint is
   *   `/^[a-z]([a-zA-Z0-9_-]*[a-zA-Z0-9])*$/` — must start with a
   *   lowercase letter.
   * - JSX destructured identifiers can't start with a digit;
   *   `const X = ({ 5050 }) => ...` is a syntax error and the
   *   Canvas code editor can't open the component.
   * - Drupal config map keys reject empty strings.
   *
   * The separator picks the prefix style. Pass `'_'` for snake_case
   * outputs (SDC prop keys, component machineNames) so the prefix
   * reads `cg_5050`; pass `''` for camelCase outputs (Code Component
   * prop keys) so it reads `cg5050`. Examples:
   *   "5050"     + "_" → "cg_5050"
   *   "5050"     + ""  → "cg5050"
   *   "richText" + "_" → "richText"   (unchanged — already valid)
   *   ""         + "_" → "cg_"        (final fallback; callers
   *                                    should handle empty upstream)
   */
  public static function prefixIfNeeded(string $value, string $separator = '_'): string {
    if ($value === '' || preg_match('/^[0-9]/', $value) === 1) {
      return 'cg' . $separator . $value;
    }
    return $value;
  }

}
