<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Scaffold;

/**
 * Writes scaffold files for one normalized component to disk.
 *
 * Implementations target a specific Canvas component flavor (SDC,
 * Code Component) and produce the file layout that flavor expects.
 * Both emit barebones output per ADR-0005: one outer `<div>`, one
 * inner `<div>` per prop, one inner `<div>` with slot block per
 * declared slot. No styling, no semantic HTML, no opinions.
 */
interface ScaffoldEmitterInterface {

  /**
   * Writes files for one component to the given output directory.
   *
   * @return list<string>
   *   The list of files written, relative paths from $outputDir.
   */
  public function emit(NormalizedComponent $component, string $outputDir): array;

}
