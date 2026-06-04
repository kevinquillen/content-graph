<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Inventory of external references found in one Cohesion component's
 * canvas tree.
 *
 * Drives two distinct operator-facing outputs:
 *
 * - **DEPENDENCIES.md** at the output directory root. Aggregates
 *   references across every scaffolded component into a single
 *   checklist of "what other Drupal config + entities you need on
 *   the destination site." Built from these per-component records.
 * - **Per-component review notes** for empty cohesion_components.
 *   The category drives the note text (drupal-block wrapper vs.
 *   composite-pattern wrapper vs. pure-primitive vs. view/custom
 *   element wrapper).
 *
 * All five lists are deduplicated and ordered as encountered during
 * the canvas-tree walk.
 */
final readonly class CanvasDependencies {

  /**
   * @param list<string> $drupalBlockPluginIds
   *   Drupal block plugin ids extracted from `drupal-block` render
   *   elements (read from model[uuid].settings.block). E.g.
   *   ['customtestblock', 'system_main_block'].
   * @param list<string> $cohesionComponentRefs
   *   Other Cohesion components referenced via `componentId` in
   *   this component's canvas. Composite / wrapper indicator.
   *   E.g. ['cpt_webform', 'cpt_blog_header'].
   * @param list<string> $viewElementUids
   *   UIDs of Cohesion view-integration render elements. E.g.
   *   ['site_studio_views_element']. Each one is typically a
   *   View; the operator needs to identify which View(s) are
   *   bound at runtime.
   * @param list<string> $customRenderElementUids
   *   Canvas-tree node UIDs that are NOT in Cohesion's known
   *   built-in set — almost certainly custom Cohesion module
   *   code on the source site. E.g. ['dh_rawhtml_element',
   *   'ectr_supplier_history_element']. These cannot be exported
   *   as Drupal config; they require manual porting to a Canvas
   *   equivalent.
   * @param bool $hasOnlyPrimitives
   *   TRUE when every UID seen is in the built-in set AND no
   *   componentId references are present. Indicates the component
   *   is a pure styling/decoration wrapper.
   */
  public function __construct(
    public array $drupalBlockPluginIds = [],
    public array $cohesionComponentRefs = [],
    public array $viewElementUids = [],
    public array $customRenderElementUids = [],
    public bool $hasOnlyPrimitives = TRUE,
  ) {
  }

  /**
   * Returns TRUE when nothing was collected — no Drupal blocks, no
   * Cohesion component refs, no views, no custom elements. Used to
   * decide whether DEPENDENCIES.md needs a section for this
   * component at all.
   */
  public function isEmpty(): bool {
    return $this->drupalBlockPluginIds === []
      && $this->cohesionComponentRefs === []
      && $this->viewElementUids === []
      && $this->customRenderElementUids === [];
  }

}
