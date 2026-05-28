<?php

declare(strict_types=1);

namespace Drupal\content_graph_site_studio\Json;

/**
 * Extracts entity references from a Cohesion json_values blob.
 *
 * Cohesion encodes references inline in its model fields using the
 * pattern `[scheme:entity_type:uuid]`. Two patterns observed in real
 * Site Studio sites:
 *
 * - `[media-reference:media:UUID]` — references a Media entity
 * - `[media-reference:file:UUID]` — references a File entity
 *
 * The provider's discoverEdges() runs this walker against the blob
 * to surface every referenced entity, so the closure walker pulls
 * them into the export package alongside the cohesion_layout entity.
 *
 * Stateless and deterministic; safe to call repeatedly. The regex
 * accepts UUIDs in canonical 36-character hyphenated form OR 32-
 * character hex form (Cohesion historically used both depending on
 * its version).
 */
final readonly class CohesionJsonReferenceWalker {

  /**
   * Matches `[<scheme>:<entity_type>:<uuid>]` reference tokens.
   *
   * - <scheme>: any lowercase token (e.g. `media-reference`)
   * - <entity_type>: any lowercase Drupal-style entity type id
   * - <uuid>: 32 hex chars (compact) or 36 with hyphens (canonical)
   *
   * Non-capturing groups would be slightly faster but the captured
   * shape is more readable at the call site.
   */
  private const REFERENCE_PATTERN = '/\[([a-z0-9_-]+):([a-z0-9_-]+):([a-f0-9-]{32,40})\]/i';

  /**
   * Returns every distinct (entity_type, uuid) pair referenced.
   *
   * Deduplicates: a single media item referenced from many model
   * fields yields one tuple. Order is preserved by first occurrence
   * so debug output is stable.
   *
   * @param string $json
   *   Raw json_values content. Need not be valid JSON — the walker
   *   only scans for the bracket-form reference pattern, so partial
   *   or corrupt JSON still surfaces references.
   *
   * @return list<array{entity_type: string, uuid: string}>
   */
  public function extractReferences(string $json): array {
    if ($json === '') {
      return [];
    }
    preg_match_all(self::REFERENCE_PATTERN, $json, $matches, PREG_SET_ORDER);
    $seen = [];
    $out = [];
    foreach ($matches as $m) {
      $entityType = strtolower($m[2]);
      $uuid = strtolower($m[3]);
      // Normalize the 32-char compact form to canonical 36-char
      // hyphenated form — content_graph's matcher expects the
      // canonical shape.
      $uuid = $this->normalizeUuid($uuid);
      if ($uuid === NULL) {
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
