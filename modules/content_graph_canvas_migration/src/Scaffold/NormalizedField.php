<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Scaffold;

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
   * Returns a sanitized prop name suitable for SDC / JSX.
   *
   * Replaces hyphens with underscores. SDC props are typically
   * snake_case; the JSON-schema-ish prop name also has to be a
   * valid identifier when used as a destructured JSX variable.
   */
  public function sanitizedPropName(): string {
    return str_replace('-', '_', $this->machineName);
  }

}
