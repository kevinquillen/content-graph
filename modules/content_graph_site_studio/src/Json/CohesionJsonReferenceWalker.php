<?php

declare(strict_types=1);

namespace Drupal\content_graph_site_studio\Json;

/**
 * Extracts entity references from a Cohesion json_values blob.
 *
 * Cohesion's source-of-truth reference vocabulary is defined in
 * `Drupal\cohesion\LayoutCanvas\LayoutCanvas`:
 *
 *   const MEDIA_REFERENCE_REGEX = '/\[media-reference:(.*?)\]/m';
 *   const LINK_REFERENCE_REGEX  = '/([a-z_-]+)::(\d+)/m';
 *   const ENTITY_REFERENCES = [
 *     ['id' => 'entity',   'type' => 'entity_type'],
 *     ['id' => 'entityId', 'type' => 'entityType'],
 *   ];
 *
 * Plus `Element::isComponentContent()` which treats any canvas
 * element carrying `componentContentId` as a reference to a
 * `component_content` entity (the cc_ prefix is stripped).
 *
 * This walker covers all four shapes:
 *
 * - **Bracket form** (`[media-reference:type:UUID]`) — handles
 *   media and file references.
 * - **componentContentId form** (`"componentContentId":"cc_<UUID>"`)
 *   — Cohesion content templates referenced inline.
 * - **Link form** (`type::numericId`) — Cohesion's link-as-text
 *   shape. Uses LOCAL IDs, NOT UUIDs — the walker surfaces these
 *   so the provider can resolve them and warn about the cross-site
 *   instability.
 * - **Paired-key form** (`{entity, entity_type}` and `{entityId,
 *   entityType}`) — Cohesion's entity-reference form elements
 *   (Block reference, Node reference, Media reference (entity),
 *   Taxonomy reference, etc.). The target entity type lives in a
 *   sibling key within the same JSON object, so this requires
 *   parsed-JSON walking rather than regex. Cohesion's
 *   `LayoutCanvas::getEntityReferences()` is the reference
 *   implementation (see ENTITY_REFERENCES constant). Zero
 *   occurrences on ECT landing pages today; ships covered because
 *   block/node reference elements are widely-used Cohesion
 *   features on other sites.
 *
 * The walker is stateless and deterministic; safe to call
 * repeatedly. Heterogeneous return values (UUID-based vs local-
 * ID-based references) carry a `kind` discriminator so the
 * provider can route each appropriately.
 */
final readonly class CohesionJsonReferenceWalker {

  /**
   * Bracket form: `[scheme:entity_type:uuid]`.
   *
   * Mirrors Cohesion's MEDIA_REFERENCE_REGEX but is also tolerant
   * of arbitrary schemes for forward compatibility (Cohesion's
   * own constant matches anything inside `[media-reference:...]`).
   * Captures UUIDs in canonical 36-char hyphenated form OR compact
   * 32-char hex form.
   */
  private const BRACKET_REFERENCE_PATTERN = '/\[([a-z0-9_-]+):([a-z0-9_-]+):([a-f0-9-]{32,40})\]/i';

  /**
   * ComponentContentId form: `"componentContentId":"cc_<uuid>"`.
   *
   * Detected via the JSON-encoded key/value pair shape. The `cc_`
   * prefix is Cohesion's convention (`Element::getComponentContentId()`
   * strips it). The trailing UUID is canonical hyphenated.
   */
  private const COMPONENT_CONTENT_PATTERN = '/"componentContentId"\s*:\s*"cc_([a-f0-9-]{32,40})"/i';

  /**
   * Link form: `<entity_type>::<numeric_id>` inside a JSON string.
   *
   * Mirrors Cohesion's LINK_REFERENCE_REGEX. The numeric ID is a
   * LOCAL entity ID, which is unstable across sites — the provider
   * surfaces a warning when these are found because the json_values
   * blob's local-ID references will silently drift on cross-site
   * transfer.
   *
   * Match restricted to inside double-quotes to avoid catching the
   * common `width::1fr` / `breakpoint::md` etc. CSS-grid syntax
   * Cohesion uses elsewhere (those are values, not references).
   * The character class for the type segment matches Cohesion's
   * own `[a-z_-]+`.
   */
  private const LINK_REFERENCE_PATTERN = '/"([a-z_-]+)::(\d+)"/i';

  /**
   * Paired-key reference shapes from Cohesion's ENTITY_REFERENCES.
   *
   * Each pair: [identifier key, entity-type key]. When a JSON
   * object contains BOTH keys, the values pair into a reference
   * (target_id = identifier value; target_entity_type = the
   * entity-type value). Used by Cohesion's Block reference, Node
   * reference, Media reference (entity), Taxonomy reference, and
   * any custom form elements that wrap entity_reference.
   *
   * Mirrors Cohesion's
   * `\Drupal\cohesion\LayoutCanvas\LayoutCanvas::ENTITY_REFERENCES`.
   */
  private const PAIRED_KEY_PATTERNS = [
    ['id_key' => 'entity', 'type_key' => 'entity_type'],
    ['id_key' => 'entityId', 'type_key' => 'entityType'],
  ];

  /**
   * Returns every distinct entity reference embedded in the blob.
   *
   * Deduplicates: a single target referenced from many model fields
   * yields one tuple. Order is preserved by first occurrence for
   * stable debug output.
   *
   * Tuple shapes vary by reference kind:
   *
   *   - kind=media_bracket: { entity_type, uuid, kind }
   *   - kind=component_content: { entity_type='component_content', uuid, kind }
   *   - kind=link_local_id: { entity_type, local_id, kind } — note:
   *     no uuid; provider must resolve to a UUID via entity load
   *   - kind=paired_entity_ref: { entity_type, uuid, kind } — for
   *     Cohesion's entity-reference form-element shape
   *     ({entity, entity_type} or {entityId, entityType} sibling
   *     keys in the same JSON object)
   *
   * @return list<array{entity_type: string, kind: string, uuid?: string, local_id?: string}>
   *   Distinct reference tuples in first-occurrence order.
   */
  public function extractReferences(string $json): array {
    if ($json === '') {
      return [];
    }
    $seen = [];
    $out = [];

    // 1. Bracket form [scheme:type:uuid].
    if (preg_match_all(self::BRACKET_REFERENCE_PATTERN, $json, $matches, PREG_SET_ORDER) > 0) {
      foreach ($matches as $m) {
        $entityType = strtolower($m[2]);
        $uuid = $this->normalizeUuid(strtolower($m[3]));
        if ($uuid === NULL) {
          continue;
        }
        $key = 'bracket:' . $entityType . ':' . $uuid;
        if (isset($seen[$key])) {
          continue;
        }
        $seen[$key] = TRUE;
        $out[] = [
          'entity_type' => $entityType,
          'uuid' => $uuid,
          'kind' => 'media_bracket',
        ];
      }
    }

    // 2. componentContentId: "cc_<uuid>".
    if (preg_match_all(self::COMPONENT_CONTENT_PATTERN, $json, $matches, PREG_SET_ORDER) > 0) {
      foreach ($matches as $m) {
        $uuid = $this->normalizeUuid(strtolower($m[1]));
        if ($uuid === NULL) {
          continue;
        }
        $key = 'cc:' . $uuid;
        if (isset($seen[$key])) {
          continue;
        }
        $seen[$key] = TRUE;
        $out[] = [
          'entity_type' => 'component_content',
          'uuid' => $uuid,
          'kind' => 'component_content',
        ];
      }
    }

    // 3. Link form "type::numericId". Local-ID-based — the provider
    // handles UUID resolution + warning emission.
    if (preg_match_all(self::LINK_REFERENCE_PATTERN, $json, $matches, PREG_SET_ORDER) > 0) {
      foreach ($matches as $m) {
        $entityType = strtolower($m[1]);
        $localId = $m[2];
        // Defensively filter out grid/breakpoint-shaped values like
        // "1::1fr" — Cohesion's own regex would let `1::1fr` through
        // but it's a layout value, not an entity reference. We
        // require the LHS to look like a Drupal entity_type id
        // (letters and underscores, not pure digits).
        if ($entityType === '' || ctype_digit($entityType)) {
          continue;
        }
        $key = 'link:' . $entityType . ':' . $localId;
        if (isset($seen[$key])) {
          continue;
        }
        $seen[$key] = TRUE;
        $out[] = [
          'entity_type' => $entityType,
          'local_id' => $localId,
          'kind' => 'link_local_id',
        ];
      }
    }

    // 4. Paired-key form: requires parsed-JSON walking because the
    // target type lives in a sibling key in the same JSON object.
    // We tolerate malformed JSON by short-circuiting — the regex
    // passes above already handled what they could.
    try {
      $decoded = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $out;
    }
    if (is_array($decoded)) {
      $this->walkForPairedReferences($decoded, $seen, $out);
    }

    return $out;
  }

  /**
   * Recursively walks a decoded JSON tree for paired-key references.
   *
   * Whenever a node has both keys from one of the PAIRED_KEY_PATTERNS
   * pairs AND the values are scalar strings, emits a reference tuple.
   * Operates on the parsed tree (not the source string) so a key
   * like "entity" appearing as a substring inside an unrelated
   * string value can't false-positive.
   *
   * @param array<mixed> $node
   *   Current subtree.
   * @param array<string, bool> $seen
   *   Dedup map (key = "kind:type:uuid"); mutated across calls.
   * @param list<array<string, mixed>> $out
   *   Accumulated references; mutated across calls.
   */
  private function walkForPairedReferences(array $node, array &$seen, array &$out): void {
    // Check this level for any of the configured pairs.
    foreach (self::PAIRED_KEY_PATTERNS as $pair) {
      $idKey = $pair['id_key'];
      $typeKey = $pair['type_key'];
      if (!array_key_exists($idKey, $node) || !array_key_exists($typeKey, $node)) {
        continue;
      }
      $rawId = $node[$idKey];
      $rawType = $node[$typeKey];
      if (!is_string($rawId) || !is_string($rawType) || $rawId === '' || $rawType === '') {
        continue;
      }
      // The id value is supposed to be a UUID (Cohesion's entity-
      // reference form elements store UUIDs for content sync). If
      // it looks UUID-shaped, normalize and emit; otherwise skip —
      // a non-UUID value isn't something the closure walker can use,
      // and silently emitting bad references is worse than missing
      // them.
      $uuid = $this->normalizeUuid(strtolower($rawId));
      if ($uuid === NULL) {
        continue;
      }
      $entityType = strtolower($rawType);
      $key = 'pair:' . $entityType . ':' . $uuid;
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $out[] = [
        'entity_type' => $entityType,
        'uuid' => $uuid,
        'kind' => 'paired_entity_ref',
      ];
    }
    // Recurse into nested arrays/objects (decoded as associative
    // arrays at this point).
    foreach ($node as $value) {
      if (is_array($value)) {
        $this->walkForPairedReferences($value, $seen, $out);
      }
    }
  }

  /**
   * Returns the canonical UUID, or NULL when input isn't UUID-shaped.
   *
   * Cohesion sometimes stores UUIDs without hyphens (32 hex chars).
   * Insert hyphens at the canonical positions so downstream lookups
   * by UUID match against Drupal's entity storage.
   */
  private function normalizeUuid(string $uuid): ?string {
    $clean = str_replace('-', '', $uuid);
    if (strlen($clean) !== 32 || !ctype_xdigit($clean)) {
      return NULL;
    }
    return sprintf(
      '%s-%s-%s-%s-%s',
      substr($clean, 0, 8),
      substr($clean, 8, 4),
      substr($clean, 12, 4),
      substr($clean, 16, 4),
      substr($clean, 20, 12),
    );
  }

}
