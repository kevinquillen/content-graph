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
   * Bracket-form tuples carry kind='media_bracket' for downstream
   * routing.
   */
  public function testBracketFormHasKindMediaBracket(): void {
    $refs = $this->walker->extractReferences(
      '"[media-reference:media:13854161-1f0d-4156-8b75-023dfc92a1a7]"',
    );
    $this->assertSame('media_bracket', $refs[0]['kind']);
  }

  /**
   * componentContentId form: extracts a component_content reference.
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
   * componentContentId is dedupe-aware: same UUID referenced from
   * multiple places yields one tuple.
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
   * Mixed-pattern blob: all three kinds surface and don't collide.
   */
  public function testMixedReferenceShapesAllSurface(): void {
    $blob = json_encode([
      'hero-image' => '[media-reference:media:aaaaaaaa-1111-2222-3333-444444444444]',
      'inline-block' => ['componentContentId' => 'cc_bbbbbbbb-1111-2222-3333-444444444444'],
      'cta-link' => 'node::42',
    ]);
    $refs = $this->walker->extractReferences($blob);
    $kinds = array_column($refs, 'kind');
    $this->assertContains('media_bracket', $kinds);
    $this->assertContains('component_content', $kinds);
    $this->assertContains('link_local_id', $kinds);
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
