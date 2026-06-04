<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Scaffold;

/**
 * Translates a NormalizedField into a Canvas SDC prop schema fragment.
 *
 * v1 ships a single hardcoded implementation. When Phase 1.5b lands
 * properly, the implementation delegates to `ComponentPropMapper`
 * plugins (ADR-0003) but keeps this same interface, so the scaffolder
 * and any other consumer don't change.
 */
interface PropTranslatorInterface {

  /**
   * Returns a Canvas SDC prop schema fragment for the field.
   *
   * The returned array lands verbatim under
   * `props.<sanitizedPropName>` in the generated `.component.yml`,
   * and under `props.<sanitizedPropName>` for Code Components too.
   *
   * @return array<string, mixed>
   */
  public function translate(NormalizedField $field): array;

}
