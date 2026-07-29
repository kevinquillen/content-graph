<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_site_studio\Unit;

use Drupal\content_graph_site_studio\Json\CohesionJsonReferenceWalker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Covers the JSON reference walker.
 *
 * The walker is stateless and pure — no Drupal bootstrap needed.
 * Tests exercise: realistic blob extraction, deduplication,
 * UUID normalization (hyphenated vs compact 32-char form),
 * mixed reference schemes, malformed input.
 */
#[Group('content_graph_site_studio')]
final class CohesionJsonReferenceWalkerTest extends TestCase {

  /**
   * The reference walker under test.
   */
  private CohesionJsonReferenceWalker $walker;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->walker = new CohesionJsonReferenceWalker();
  }

  /**
   * Standard inline reference token is extracted.
   */
  public function testExtractsCanonicalMediaReference(): void {
    $json = '{"some_field":"[media-reference:media:13854161-1f0d-4156-8b75-023dfc92a1a7]"}';
    $refs = $this->walker->extractReferences($json);
    $this->assertCount(1, $refs);
    $this->assertSame('media', $refs[0]['entity_type']);
    $this->assertSame('13854161-1f0d-4156-8b75-023dfc92a1a7', $refs[0]['uuid']);
  }

  /**
   * Two reference schemes (media + file) both surface as distinct edges.
   *
   * Cohesion uses `[media-reference:media:...]` for media library items
   * and `[media-reference:file:...]` for raw file references — both real
   * patterns observed on the energize-ct-redesign site.
   */
  public function testExtractsBothMediaAndFileReferences(): void {
    $json = json_encode([
      'card_image' => '[media-reference:media:13854161-1f0d-4156-8b75-023dfc92a1a7]',
      'pdf_link'   => '[media-reference:file:9bdb9d7d-d999-4b9b-9111-eb60667c045f]',
    ]);
    $refs = $this->walker->extractReferences($json);
    $this->assertCount(2, $refs);
    $byType = array_column($refs, 'entity_type', 'entity_type');
    $this->assertArrayHasKey('media', $byType);
    $this->assertArrayHasKey('file', $byType);
  }

  /**
   * Duplicate references collapse to a single tuple.
   *
   * A media item used in multiple model fields shouldn't blow up
   * the edge count.
   */
  public function testDeduplicatesRepeatedReferences(): void {
    $json = str_repeat('[media-reference:media:13854161-1f0d-4156-8b75-023dfc92a1a7] ', 5);
    $refs = $this->walker->extractReferences($json);
    $this->assertCount(1, $refs);
  }

  /**
   * Compact 32-char UUIDs normalize to canonical 36-char form.
   *
   * Cohesion's older versions stored UUIDs without hyphens in some
   * cases; downstream matcher lookups expect the canonical form.
   */
  public function testCompactUuidIsNormalizedToCanonicalForm(): void {
    $json = '[media-reference:media:138541611f0d41568b75023dfc92a1a7]';
    $refs = $this->walker->extractReferences($json);
    $this->assertCount(1, $refs);
    $this->assertSame('13854161-1f0d-4156-8b75-023dfc92a1a7', $refs[0]['uuid']);
  }

  /**
   * Empty input yields empty output without throwing.
   */
  public function testEmptyInputProducesEmptyOutput(): void {
    $this->assertSame([], $this->walker->extractReferences(''));
    $this->assertSame([], $this->walker->extractReferences('{}'));
  }

  /**
   * Non-reference text passes through cleanly — no false positives.
   *
   * A model field containing a hex string that happens to look like
   * a uuid but isn't inside our bracket pattern stays out.
   */
  public function testIgnoresHexStringsOutsideTheReferencePattern(): void {
    $json = '"some plain text with 13854161-1f0d-4156-8b75-023dfc92a1a7 inside"';
    $this->assertSame([], $this->walker->extractReferences($json));
  }

  /**
   * Bracket-form tuples carry kind='media_bracket'.
   *
   * The kind discriminator drives downstream routing.
   */
  public function testBracketFormHasKindMediaBracket(): void {
    $refs = $this->walker->extractReferences(
      '"[media-reference:media:13854161-1f0d-4156-8b75-023dfc92a1a7]"',
    );
    $this->assertSame('media_bracket', $refs[0]['kind']);
  }

  /**
   * ComponentContentId form: extracts a component_content reference.
   *
   * The `cc_` prefix is stripped (matches Cohesion's own
   * Element::getComponentContentId() behavior), entity_type is
   * hardcoded to component_content, kind discriminator surfaces.
   */
  public function testExtractsComponentContentReference(): void {
    $json = '"componentContentId":"cc_e46ba86e-d6dc-42fe-8cbf-5cf2e3b15c13"';
    $refs = $this->walker->extractReferences($json);
    $this->assertCount(1, $refs);
    $this->assertSame('component_content', $refs[0]['entity_type']);
    $this->assertSame('e46ba86e-d6dc-42fe-8cbf-5cf2e3b15c13', $refs[0]['uuid']);
    $this->assertSame('component_content', $refs[0]['kind']);
  }

  /**
   * ComponentContentId extraction is dedupe-aware.
   *
   * The same UUID referenced from multiple places yields one tuple.
   */
  public function testComponentContentDeduplicates(): void {
    $json = str_repeat('"componentContentId":"cc_e46ba86e-d6dc-42fe-8cbf-5cf2e3b15c13" ', 5);
    $refs = array_filter(
      $this->walker->extractReferences($json),
      static fn (array $r): bool => $r['kind'] === 'component_content',
    );
    $this->assertCount(1, $refs);
  }

  /**
   * Link form: extracts <entity_type>::<numeric_id> from JSON values.
   *
   * Surfaces with kind=link_local_id and a local_id field instead
   * of uuid — the provider resolves to UUID via entity load.
   */
  public function testExtractsLinkLocalIdReference(): void {
    $json = '"some_url":"node::123"';
    $refs = $this->walker->extractReferences($json);
    $this->assertCount(1, $refs);
    $this->assertSame('node', $refs[0]['entity_type']);
    $this->assertSame('123', $refs[0]['local_id']);
    $this->assertSame('link_local_id', $refs[0]['kind']);
    $this->assertArrayNotHasKey('uuid', $refs[0], 'Link form is local-id-based; UUID resolution is the provider\'s job.');
  }

  /**
   * Link-form pattern does NOT match grid/layout values like "1::1fr".
   *
   * Cohesion's own LINK_REFERENCE_REGEX would match these as false
   * positives; we filter by requiring the left side to look like a
   * Drupal entity-type id (letters and underscores, not pure digits).
   */
  public function testLinkFormIgnoresGridLayoutValues(): void {
    $json = '"gridSpan":"1::1fr"';
    $refs = array_filter(
      $this->walker->extractReferences($json),
      static fn (array $r): bool => $r['kind'] === 'link_local_id',
    );
    $this->assertCount(0, $refs, 'CSS grid values like "1::1fr" must not be treated as entity references.');
  }

  /**
   * Mixed-pattern blob: all four kinds surface and don't collide.
   */
  public function testMixedReferenceShapesAllSurface(): void {
    $blob = json_encode([
      'hero-image' => '[media-reference:media:aaaaaaaa-1111-2222-3333-444444444444]',
      'inline-block' => ['componentContentId' => 'cc_bbbbbbbb-1111-2222-3333-444444444444'],
      'cta-link' => 'node::42',
      'block-element' => ['entity' => 'cccccccc-1111-2222-3333-444444444444', 'entity_type' => 'block_content'],
    ]);
    $refs = $this->walker->extractReferences($blob);
    $kinds = array_column($refs, 'kind');
    $this->assertContains('media_bracket', $kinds);
    $this->assertContains('component_content', $kinds);
    $this->assertContains('link_local_id', $kinds);
    $this->assertContains('paired_entity_ref', $kinds);
  }

  /**
   * Paired-key shape (`{entity, entity_type}`) extracts a reference.
   *
   * Surfaces as paired_entity_ref with the UUID and named entity type.
   *
   * This is Cohesion's entity-reference form-element shape — used
   * by Block reference, Node reference, Media reference (entity),
   * Taxonomy reference, and any custom widget that wraps
   * entity_reference. Mirrors `LayoutCanvas::ENTITY_REFERENCES`
   * (`['id' => 'entity', 'type' => 'entity_type']`).
   */
  public function testPairedEntityKeyExtractsBlockContentReference(): void {
    $blob = json_encode([
      'model' => [
        'instance-uuid' => [
          'block-field-uuid' => [
            'entity' => 'cccccccc-1111-2222-3333-444444444444',
            'entity_type' => 'block_content',
          ],
        ],
      ],
    ]);
    $refs = $this->walker->extractReferences($blob);
    $paired = array_filter($refs, static fn (array $r): bool => $r['kind'] === 'paired_entity_ref');
    $this->assertCount(1, $paired, 'One paired-key reference extracted.');
    $ref = reset($paired);
    $this->assertSame('block_content', $ref['entity_type']);
    $this->assertSame('cccccccc-1111-2222-3333-444444444444', $ref['uuid']);
  }

  /**
   * Second paired-key shape (`{entityId, entityType}`) handled too.
   *
   * Cohesion's second ENTITY_REFERENCES entry. Same semantics as
   * the first; older form elements use these key names.
   */
  public function testPairedEntityIdShapeIsAlsoExtracted(): void {
    $blob = json_encode([
      'model' => [
        'instance-uuid' => [
          'node-field-uuid' => [
            'entityId' => 'dddddddd-1111-2222-3333-444444444444',
            'entityType' => 'node',
          ],
        ],
      ],
    ]);
    $refs = $this->walker->extractReferences($blob);
    $paired = array_filter($refs, static fn (array $r): bool => $r['kind'] === 'paired_entity_ref');
    $this->assertCount(1, $paired);
    $ref = reset($paired);
    $this->assertSame('node', $ref['entity_type']);
    $this->assertSame('dddddddd-1111-2222-3333-444444444444', $ref['uuid']);
  }

  /**
   * Paired-key form is dedupe-aware.
   *
   * The same target referenced from multiple field positions yields
   * one tuple.
   */
  public function testPairedEntityRefDeduplicates(): void {
    $blob = json_encode([
      'model' => [
        'a' => ['entity' => 'eeeeeeee-1111-2222-3333-444444444444', 'entity_type' => 'node'],
        'b' => ['entity' => 'eeeeeeee-1111-2222-3333-444444444444', 'entity_type' => 'node'],
      ],
    ]);
    $refs = array_filter(
      $this->walker->extractReferences($blob),
      static fn (array $r): bool => $r['kind'] === 'paired_entity_ref',
    );
    $this->assertCount(1, $refs);
  }

  /**
   * Partial paired keys (only one of the two) are NOT references.
   *
   * A node containing just "entity" without "entity_type" — or vice
   * versa — isn't a Cohesion entity-reference. Often appears when
   * "entity" or "entityId" is used as a label string elsewhere.
   */
  public function testPartialPairedKeysAreIgnored(): void {
    $blob = json_encode([
      'model' => [
        'a' => ['entity' => 'ffffffff-1111-2222-3333-444444444444'],
        'b' => ['entityType' => 'node'],
      ],
    ]);
    $refs = array_filter(
      $this->walker->extractReferences($blob),
      static fn (array $r): bool => $r['kind'] === 'paired_entity_ref',
    );
    $this->assertCount(0, $refs);
  }

  /**
   * Non-UUID values in paired-key form are skipped.
   *
   * They are not silently emitted as broken references.
   *
   * Cohesion's entity-reference elements MUST store UUIDs for
   * cross-site sync; a non-UUID value here would indicate a bug or
   * a non-content reference. Better to skip than to emit a
   * reference the closure walker can't resolve.
   */
  public function testPairedKeyWithNonUuidValueIsSkipped(): void {
    $blob = json_encode([
      'model' => [
        'a' => ['entity' => 'some-machine-name', 'entity_type' => 'view'],
      ],
    ]);
    $refs = array_filter(
      $this->walker->extractReferences($blob),
      static fn (array $r): bool => $r['kind'] === 'paired_entity_ref',
    );
    $this->assertCount(0, $refs);
  }

  /**
   * Malformed JSON falls back to regex-only patterns gracefully.
   *
   * If json_decode throws, the walker still returns whatever the
   * regex passes found. No exception escapes to the caller.
   */
  public function testMalformedJsonReturnsRegexResultsWithoutThrowing(): void {
    // The blob is parseable JSON for the regex (the bracket-pattern
    // is a substring), but it has trailing garbage that would make
    // json_decode fail.
    $blob = '{"a":"[media-reference:media:aaaaaaaa-1111-2222-3333-444444444444]"} GARBAGE';
    $refs = $this->walker->extractReferences($blob);
    // Regex still extracts the bracket reference.
    $this->assertCount(1, array_filter($refs, static fn (array $r): bool => $r['kind'] === 'media_bracket'));
    // Paired-key walk gets nothing because json_decode threw.
    $this->assertCount(0, array_filter($refs, static fn (array $r): bool => $r['kind'] === 'paired_entity_ref'));
  }

  /**
   * Realistic multi-component blob walks correctly.
   *
   * Mirrors the structure observed in energize-ct-redesign node 36:
   * model entries keyed by instance UUID, each with field UUIDs
   * whose values include the reference tokens.
   */
  public function testWalksRealisticMultiComponentBlob(): void {
    $blob = [
      'canvas' => [
        ['uuid' => '8a8eb0fb-16bc-4661-bf68-c4aee47996dc', 'componentId' => 'cpt_ect_hero', 'type' => 'component'],
      ],
      'model' => [
        '8a8eb0fb-16bc-4661-bf68-c4aee47996dc' => [
          'hero-image-uuid' => '[media-reference:media:aaaaaaaa-1111-2222-3333-444444444444]',
          'hero-pdf-uuid'   => '[media-reference:file:bbbbbbbb-1111-2222-3333-444444444444]',
        ],
        'fc3c1e4c-b1d3-4235-905e-cb6f920120fb' => [
          'multi-promo-image-uuid' => '[media-reference:media:cccccccc-1111-2222-3333-444444444444]',
        ],
      ],
    ];
    $refs = $this->walker->extractReferences(json_encode($blob));
    $this->assertCount(3, $refs);
    $uuids = array_column($refs, 'uuid');
    $this->assertContains('aaaaaaaa-1111-2222-3333-444444444444', $uuids);
    $this->assertContains('bbbbbbbb-1111-2222-3333-444444444444', $uuids);
    $this->assertContains('cccccccc-1111-2222-3333-444444444444', $uuids);
  }

}
