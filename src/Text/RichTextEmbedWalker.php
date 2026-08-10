<?php

declare(strict_types=1);

namespace Drupal\content_graph\Text;

/**
 * Regex-based walker for entity embeds in rich text.
 *
 * An embed is any tag carrying BOTH `data-entity-type` and
 * `data-entity-uuid`. The attribute pair is the contract, not the tag
 * name:
 *
 *   <drupal-media data-entity-type="media" data-entity-uuid="abc-123"
 *     data-align="left"></drupal-media>
 *
 *   <drupal-entity data-entity-type="node" data-entity-uuid="abc-123">
 *   </drupal-entity>
 *
 *   <img src="/sites/default/files/inline-images/x.png"
 *     data-entity-type="file" data-entity-uuid="abc-123" />
 *
 *   <a href="/sites/default/files/report.pdf"
 *     data-entity-type="file" data-entity-uuid="abc-123">Report</a>
 *
 * Matching only `<drupal-media>` and `<drupal-entity>` was a real blind
 * spot rather than a tidy scope limit. Core's `editor_file_reference`
 * filter stamps the same attribute pair onto `<img>` and `<a>` whenever a
 * file is inserted through CKEditor rather than the media library, and
 * that filter is enabled in `full_html` on sites that use it. Those files
 * were therefore absent from the closure, so a promotion package omitted
 * images that were plainly visible in the body, and an orphan audit would
 * have reported them as unreferenced.
 *
 * Self-closing variants are valid HTML and match the same way.
 *
 * Implementation choices:
 *
 * - **Regex, not DOMDocument.** The attributes we care about are
 *   well-formed, being produced by Drupal's text filters rather than
 *   arbitrary editor input. Regex is faster and produces deterministic
 *   dedup. If we ever hit a case where regex misses a real embed, swap to
 *   DOMDocument.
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
   * Matches the OPENING tag of any element (self-closing or container).
   *
   * We only need the opening tag's attributes. A closing tag
   * (`</drupal-media>`) carries no reference info, and requiring a letter
   * immediately after `<` excludes closing tags, comments and doctypes
   * without any extra checks.
   *
   * Captures the tag name and the attribute block. Per-attribute
   * extraction runs over the attribute block in a second pass so
   * attribute order is irrelevant. The tag name capture is retained for
   * debugging even though matching no longer keys on it.
   */
  private const TAG_PATTERN = '/<([a-z][a-z0-9-]*)\b([^>]*?)\/?>/is';

  /**
   * Substring every embed must contain, used to skip work cheaply.
   *
   * Since the walker now considers every tag rather than two named ones,
   * both the whole-string pre-filter and the per-tag skip below matter
   * for keeping a long body cheap to scan.
   */
  private const EMBED_MARKER = 'data-entity-uuid';

  /**
   * Extracts a named attribute from an attribute block string.
   *
   * Handles JSON-escaped, double-quoted, single-quoted, and (rarely)
   * unquoted values. Drupal core filters emit double-quoted; tolerant
   * of variants for robustness against editor-pasted markup.
   *
   * The escaped branch has to come first. When markup is embedded in a
   * JSON string the attribute reads `data-entity-type=\"media\"`, and
   * the character after `=` is a backslash rather than a quote, so both
   * quoted branches decline and the unquoted fallback swallows the
   * whole `\"media\"` run to the next space. That is how entity types
   * carrying literal backslashes and quotes reached the edge table,
   * where they matched no real entity type and made every embed inside
   * a Site Studio json_values blob unresolvable.
   */
  private const ATTR_PATTERN_PREFIX = '/\b%s\s*=\s*(?:\\\\"([^"\\\\]*)\\\\"|"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

  /**
   * {@inheritdoc}
   */
  public function extractEmbeds(string $html): array {
    if ($html === '' || stripos($html, self::EMBED_MARKER) === FALSE) {
      // Cheap pre-filter, and an exact one: no tag can be an embed
      // without this attribute, so most rich text exits here.
      return [];
    }
    $seen = [];
    $out = [];
    if (preg_match_all(self::TAG_PATTERN, $html, $matches, PREG_SET_ORDER) === 0) {
      return [];
    }
    foreach ($matches as $match) {
      $attrs = $match[2] ?? '';
      if (stripos($attrs, 'data-entity-') === FALSE) {
        // Skips the ordinary markup surrounding an embed without paying
        // for two attribute regexes per tag.
        continue;
      }
      $entityType = $this->extractAttribute($attrs, 'data-entity-type');
      $uuid = $this->extractAttribute($attrs, 'data-entity-uuid');
      if ($entityType === NULL || $uuid === NULL || $entityType === '' || $uuid === '') {
        continue;
      }
      $entityType = strtolower($entityType);
      $uuid = strtolower($uuid);
      // Anything still carrying a quote or backslash was not parsed
      // cleanly, and an entity type that no storage will ever match is
      // worse than no edge at all: it survives into the projection and
      // then reports as a missing dependency at package time. Drop it
      // rather than propagate it.
      if (
        strpbrk($entityType, "\"'\\ ") !== FALSE
        || strpbrk($uuid, "\"'\\ ") !== FALSE
      ) {
        continue;
      }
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
    // Escaped populates $m[1], quoted variants $m[2] or $m[3], and
    // unquoted $m[4]. PCRE sets non-matching alternation groups to
    // empty string (NOT unset), so `??` doesn't fall through cleanly:
    // walk the candidates and pick the first non-empty one.
    foreach ([$m[1] ?? '', $m[2] ?? '', $m[3] ?? '', $m[4] ?? ''] as $candidate) {
      if ($candidate !== '') {
        return $candidate;
      }
    }
    return '';
  }

}
