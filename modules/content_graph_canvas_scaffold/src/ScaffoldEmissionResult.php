<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Output of one emitter run for one component.
 *
 * Carries the relative file paths written + any operator-facing
 * review notes captured during translation. The drush command
 * aggregates notes across all emitted components into one root
 * REVIEW_NOTES.md so operators can see every prompt in one place.
 */
final readonly class ScaffoldEmissionResult {

  /**
   * @param list<string> $filesWritten
   *   Relative paths from the operator's output directory.
   * @param list<string> $reviewNotes
   *   One-line notes per prop that needed operator attention.
   *   Empty when the component is fully Canvas-installable.
   */
  public function __construct(
    public array $filesWritten,
    public array $reviewNotes = [],
  ) {
  }

}
