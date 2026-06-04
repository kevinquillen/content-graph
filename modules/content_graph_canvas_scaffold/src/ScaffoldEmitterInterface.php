<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Writes scaffold files for one normalized component to disk.
 *
 * Implementations target a specific Canvas component flavor (SDC or
 * Code Component) and produce the file layout that flavor expects.
 *
 * Schema correctness (top-level `required` array, populated
 * `examples`, concrete object shapes, no Canvas-foreign annotations)
 * is the responsibility of the emitter + its injected PropTranslator.
 * Twig / JSX templates intentionally stay barebones (single `<div>`
 * wrapper, one inner per prop / slot, no styling, no semantic HTML,
 * no opinions) — themer iterates.
 */
interface ScaffoldEmitterInterface {

  /**
   * Writes files for one component to the given output directory.
   *
   * @return ScaffoldEmissionResult
   *   Files written + any review notes captured during translation.
   */
  public function emit(NormalizedComponent $component, string $outputDir): ScaffoldEmissionResult;

}
