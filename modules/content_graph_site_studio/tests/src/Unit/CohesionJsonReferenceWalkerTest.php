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
