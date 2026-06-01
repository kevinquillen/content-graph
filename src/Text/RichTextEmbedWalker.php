<?php

declare(strict_types=1);

namespace Drupal\content_graph\Text;

/**
 * Regex-based walker for `<drupal-media>` and `<drupal-entity>` embeds.
 *
 * Embed tag shapes:
 *
 *   <drupal-media
 *     data-entity-type="media"
 *     data-entity-uuid="abc-123-..."
 *     data-align="left">
 *   </drupal-media>
 *
 *   <drupal-entity
 *     data-entity-type="node"
 *     data-entity-uuid="abc-123-...">
 *   </drupal-entity>
 *
 *   Self-closing variants <drupal-media .../> are also valid HTML.
 *
 * Implementation choices:
 *
 * - **Regex, not DOMDocument.** The two tag names are stable, the
 *   attributes we care about are well-formed (Drupal's text filters
 *   produce them, not arbitrary editor input). Regex is faster
 *   and produces deterministic dedup. If we ever hit a case where
 *   regex misses a real embed, swap to DOMDocument.
 * - **Attribute order doesn't matter.** Each tag's attributes are
 *   captured wholesale, then individual attributes extracted by
 *   independent regex sweeps so any attribute order works.
 * - **Both data-entity-uuid AND data-entity-type required.** Tags
 *   missing either are skipped silently (they can't be resolved
 *   to a closure-walker target anyway).
 * - **Pure & stateless.** Inject directly; no setup needed.
 */
final readonly class RichTextEmbedWalker implements RichTextEmbedWalkerInterface {

  /**
   * Matches the OPENING tag of an embed (self-closing or container).
   *
   * We only need the opening tag's attributes — the closing tag
   * (`</drupal-media>`) doesn't carry any reference info. Matching
   * just the opening tag is simpler and avoids PCRE quirks with
   * backreferences inside lookaheads.
   *
   * Captures the tag name and the attribute block. Per-attribute
   * extraction runs over the attribute block in a second pass so
   * attribute order is irrelevant.
   *
   * `\s` allows newlines / multiple spaces between attributes
   * (Drupal's text filter pretty-prints sometimes).
   */
  private const TAG_PATTERN = '/<(drupal-media|drupal-entity)\b([^>]*?)\/?>/is';

  /**
   * Extracts a named attribute from an attribute block string.
   *
   * Handles double-quoted, single-quoted, and (rarely) unquoted
   * values. Drupal core filters emit double-quoted; tolerant of
   * variants for robustness against editor-pasted markup.
   */
  private const ATTR_PATTERN_PREFIX = '/\b%s\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

  /**
   * {@inheritdoc}
   */
  public function extractEmbeds(string $html): array {
    if ($html === '' || stripos($html, 'drupal-') === FALSE) {
      // Cheap pre-filter — most rich text has no embeds at all.
      return [];
    }
    $seen = [];
    $out = [];
    if (preg_match_all(self::TAG_PATTERN, $html, $matches, PREG_SET_ORDER) === 0) {
      return [];
    }
    foreach ($matches as $match) {
      $attrs = $match[2] ?? '';
      $entityType = $this->extractAttribute($attrs, 'data-entity-type');
      $uuid = $this->extractAttribute($attrs, 'data-entity-uuid');
      if ($entityType === NULL || $uuid === NULL || $entityType === '' || $uuid === '') {
        continue;
      }
      $entityType = strtolower($entityType);
      $uuid = strtolower($uuid);
      $key = $entityType . ':' . $uuid;
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $out[] = [
        'entity_type' => $entityType,
        'uuid' => $uuid,
      ];
    }
    return $out;
  }

  /**
   * Pulls one named attribute's value out of a tag's attribute block.
   *
   * Returns NULL when the attribute isn't present. Returns the empty
   * string when the attribute is present but empty (different signal —
   * caller skips both, but the distinction is captured cleanly).
   */
  private function extractAttribute(string $attrs, string $name): ?string {
    $pattern = sprintf(self::ATTR_PATTERN_PREFIX, preg_quote($name, '/'));
    if (preg_match($pattern, $attrs, $m) !== 1) {
      return NULL;
    }
    // Quoted variants populate $m[1] or $m[2]; unquoted populates $m[3].
    // PCRE sets non-matching alternation groups to empty string (NOT
    // unset), so `??` doesn't fall through cleanly — we have to walk
    // candidates and pick the first non-empty one.
    foreach ([$m[1] ?? '', $m[2] ?? '', $m[3] ?? ''] as $candidate) {
      if ($candidate !== '') {
        return $candidate;
      }
    }
    return '';
  }

}
