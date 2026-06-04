<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_scaffold;

/**
 * Translates a NormalizedField into a Canvas-installable prop schema.
 *
 * v1 ships a single hardcoded implementation. When Phase 1.5b lands
 * properly, the implementation delegates to `ComponentPropMapper`
 * plugins (ADR-0003) but keeps this same interface, so the scaffolder
 * and any other consumer don't change.
 *
 * Target-aware: SDC and Code Component prop schemas diverge for a
 * couple of types (image especially) — the `$target` parameter lets
 * the implementation choose the right shape per emitter.
 */
interface PropTranslatorInterface {

  public const string TARGET_SDC = 'sdc';

  public const string TARGET_CODE = 'code';

  /**
   * Returns the Canvas-installable schema for the field.
   *
   * Output schema is intentionally annotation-free (no
   * `#requires_review` etc.) — anything operator-facing flows
   * through the `reviewNote` on the returned `PropTranslation`.
   *
   * @param string $target
   *   One of TARGET_SDC | TARGET_CODE. Determines target-specific
   *   shape choices (e.g. image $ref for Code Component, concrete
   *   object shape for SDC).
   */
  public function translate(NormalizedField $field, string $target = self::TARGET_SDC): PropTranslation;

}
