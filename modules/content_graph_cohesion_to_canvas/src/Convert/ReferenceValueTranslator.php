<?php

declare(strict_types=1);

namespace Drupal\content_graph_cohesion_to_canvas\Convert;

/**
 * Translates Cohesion-shaped reference values into Canvas-shaped
 * reference values.
 *
 * Cohesion stores entity references in `model[<instance_uuid>]` in
 * several shapes depending on field type:
 *
 * 1. **Bracket-form token** — a string like
 *    `"[media-reference:media:<uuid>]"`. Most common shape; covers
 *    media references, file references, and content references that
 *    Cohesion serializes through its bracket tokenizer.
 * 2. **Paired-key array** — an associative array already carrying
 *    `entity_type` + `uuid` keys. Some Cohesion field types emit
 *    this shape directly.
 * 3. **Link-form / internal path** — an array with an `href` key
 *    using Drupal's `internal:/<entity_type>/<id>` scheme. Resolves
 *    a local Drupal id; needs id-to-UUID lookup via the graph
 *    projection (deferred to Phase 3+ when the wider converter
 *    context owns the resolver).
 * 4. **componentContentId** — a string referring to a Cohesion
 *    component_content by its local Cohesion id. Tree-walking
 *    concern, not value-level; deferred to Phase 4 (componentContent
 *    strategy router).
 *
 * Canvas's reference shape inside the `inputs` JSON:
 *
 *     {"target_uuid": "<uuid>", "target_entity_type": "<entity_type>"}
 *
 * Multi-value props use a list of these.
 *
 * Non-reference scalars (text, numbers, booleans, plain strings)
 * pass through unchanged — the SDC component reads them however it
 * wants. This translator never mutates non-reference values.
 *
 * Stateless and pure; no Drupal bootstrap required. Resolving
 * link-form references requires a database lookup, which lives in
 * a later phase that injects the graph projection.
 */
final readonly class ReferenceValueTranslator {

  /**
   * Bracket-form regex.
   *
   * Matches `[<scheme>:<entity_type>:<uuid>]` and captures:
   * - 1: the entity_type segment (alpha, underscore)
   * - 2: the UUID (canonical 36-char hyphenated form)
   *
   * The scheme prefix (`media-reference`, `node-reference`, etc.)
   * isn't captured — we use the entity_type segment directly because
   * that's what Canvas needs.
   */
  private const BRACKET_TOKEN_PATTERN = '/\[[a-z][a-z-]*:([a-z_]+):([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})\]/i';

  /**
   * Translates one Cohesion model value into a Canvas-shaped value.
   *
   * Returns a TranslationResult: the translated value plus any
   * warning about unresolved/unsupported shapes (so the converter
   * can surface "needs Phase 3 link resolution" to the operator
   * rather than silently dropping data).
   *
   * @param mixed $value
   *   The raw value as it appears in Cohesion's model entry.
   */
  public function translate(mixed $value): TranslationResult {
    // 1. Bracket-form string token — single reference.
    if (is_string($value) && preg_match(self::BRACKET_TOKEN_PATTERN, $value, $m)) {
      return TranslationResult::translated([
        'target_uuid' => strtolower($m[2]),
        'target_entity_type' => $m[1],
      ]);
    }
    // 2. Paired-key array — already in Canvas-compatible shape, just
    //    rename keys.
    if (is_array($value) && isset($value['entity_type'], $value['uuid'])) {
      return TranslationResult::translated([
        'target_uuid' => strtolower((string) $value['uuid']),
        'target_entity_type' => (string) $value['entity_type'],
      ]);
    }
    // 3. List of paired-key arrays — multi-value reference.
    if (is_array($value) && array_is_list($value)) {
      $out = [];
      $warnings = [];
      foreach ($value as $i => $element) {
        $itemResult = $this->translate($element);
        $out[] = $itemResult->value;
        foreach ($itemResult->warnings as $w) {
          $warnings[] = '[item ' . $i . '] ' . $w;
        }
      }
      return new TranslationResult($out, $warnings);
    }
    // 4. Link-form / internal path — defer to Phase 3+ resolver.
    if (is_array($value) && isset($value['href']) && is_string($value['href']) && str_starts_with($value['href'], 'internal:/')) {
      return new TranslationResult(
        $value,
        ['link-form internal: reference left unresolved (resolution deferred to Phase 3+ converter context)'],
      );
    }
    // Default: not a reference shape, pass through unchanged.
    return TranslationResult::passthrough($value);
  }

}
