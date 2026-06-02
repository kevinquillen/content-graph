<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Convert;

/**
 * Outcome of translating one Cohesion model value.
 *
 * Carries the translated value plus any warnings (e.g. "link-form
 * reference left unresolved") so the converter can surface them
 * up to the conversion report. Warnings never cause translation to
 * fail; the value still comes through (unchanged when no Canvas
 * shape applies). The operator decides post-conversion whether to
 * intervene.
 */
final readonly class TranslationResult {

  /**
   * @param list<string> $warnings
   */
  public function __construct(
    public mixed $value,
    public array $warnings = [],
  ) {
  }

  /**
   * Factory for the common case where translation produced a
   * Canvas-shaped value with no warnings.
   */
  public static function translated(mixed $value): self {
    return new self($value);
  }

  /**
   * Factory for the common case where the value isn't a reference
   * and passes through unchanged.
   */
  public static function passthrough(mixed $value): self {
    return new self($value);
  }

}
