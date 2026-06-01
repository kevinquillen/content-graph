<?php

declare(strict_types=1);

namespace Drupal\content_graph\Text;

/**
 * Extracts inline entity-embed references from rich-text values.
 *
 * Drupal core ships `<drupal-media>` (and the older
 * `<drupal-entity>` from the entity_embed contrib module) for
 * embedding entities inside rich-text content via HTML tags with
 * `data-entity-uuid` / `data-entity-type` attributes. These
 * references are processed at render time by filters but they're
 * meaningful to content_graph: a node body with an embedded media
 * is a content_graph dependency on that media just as much as a
 * direct entity_reference field would be.
 *
 * Crucially, **the tags already use UUIDs**, so cross-site
 * portability is solved — content_graph just needs to discover the
 * references so the closure walker pulls embedded entities into
 * the export package. No bidirectional rewriting like Canvas's
 * `target_id` shape; the values transfer verbatim.
 *
 * Used by `DefaultEntityProvider::discoverEdges()` to walk
 * text-shaped fields on every entity. Also injectable into
 * submodule providers (Canvas, Site Studio) that have rich text
 * stored in custom locations (Canvas's `text_long` inputs,
 * Site Studio's `textFormat: cohesion` model fields).
 */
interface RichTextEmbedWalkerInterface {

  /**
   * Extracts every distinct embed from a rich-text value.
   *
   * Handles both `<drupal-media>` and `<drupal-entity>` tag
   * variants, both self-closing (`<tag .../>`) and container
   * (`<tag ...></tag>`) forms. Attributes can appear in any
   * order; `data-entity-uuid` and `data-entity-type` are the
   * only ones consulted for identifying the reference.
   *
   * Deduplicates: a single entity referenced from multiple
   * embeds in the same text yields one tuple.
   *
   * @param string $html
   *   Rich-text HTML. Need not be valid full HTML — the walker
   *   scans for the embed tag patterns and tolerates surrounding
   *   markup.
   *
   * @return list<array{entity_type: string, uuid: string}>
   *   Distinct embeds found, in first-occurrence order.
   */
  public function extractEmbeds(string $html): array;

}
