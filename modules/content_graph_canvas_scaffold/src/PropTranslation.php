<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Output of `PropTranslatorInterface::translate()`.
 *
 * Carries the Canvas-installable schema fragment (no `#requires_review`
 * or other Canvas-foreign annotations) and an optional operator-facing
 * review note that the command surfaces in a separate REVIEW_NOTES.md
 * — keeps the emitted schemas valid while still flagging items the
 * operator should look at.
 */
final readonly class PropTranslation {

  /**
   * @param array<string, mixed> $schema
   *   The schema fragment to write under `props.<propName>` (Code
   *   Component) or `props.properties.<propName>` (SDC).
   * @param string|null $reviewNote
   *   Optional one-line note for REVIEW_NOTES.md. NULL when nothing
   *   needs operator attention.
   */
  public function __construct(
    public array $schema,
    public ?string $reviewNote = NULL,
  ) {
  }

}
