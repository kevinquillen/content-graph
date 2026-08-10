<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Text;

use Drupal\content_graph\Text\RichTextEmbedWalker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the rich-text embed walker.
 *
 * Walker is stateless and pure — no Drupal bootstrap. Tests cover:
 * canonical drupal-media + drupal-entity tag extraction, both
 * self-closing and container forms, attribute order independence,
 * quote-style variation, dedup, prefix-only fast path, malformed
 * markup tolerance, mixed embed types in one text.
 */
#[Group('content_graph')]
final class RichTextEmbedWalkerTest extends TestCase {

  /**
   * The rich text embed walker under test.
   */
  private RichTextEmbedWalker $walker;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->walker = new RichTextEmbedWalker();
  }

  /**
   * Empty HTML yields no embeds.
   */
  public function testEmptyHtmlYieldsEmptyOutput(): void {
    $this->assertSame([], $this->walker->extractEmbeds(''));
  }

  /**
   * Plain HTML without embeds yields no embeds.
   */
  public function testPlainHtmlYieldsEmptyOutput(): void {
    $html = '<p>Just text. No embeds. <strong>Bold!</strong></p>';
    $this->assertSame([], $this->walker->extractEmbeds($html));
  }

  /**
   * Canonical container-form drupal-media embed.
   */
  public function testExtractsContainerFormDrupalMedia(): void {
    $html = '<p>Before</p><drupal-media data-entity-type="media" data-entity-uuid="aaaaaaaa-1111-2222-3333-444444444444" data-align="left"></drupal-media><p>After</p>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('media', $result[0]['entity_type']);
    $this->assertSame('aaaaaaaa-1111-2222-3333-444444444444', $result[0]['uuid']);
  }

  /**
   * Self-closing form is equally valid HTML.
   */
  public function testExtractsSelfClosingDrupalMedia(): void {
    $html = '<drupal-media data-entity-type="media" data-entity-uuid="bbbbbbbb-1111-2222-3333-444444444444" />';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('bbbbbbbb-1111-2222-3333-444444444444', $result[0]['uuid']);
  }

  /**
   * Drupal-entity tag (older entity_embed contrib module) works too.
   */
  public function testExtractsDrupalEntityTag(): void {
    $html = '<drupal-entity data-entity-type="node" data-entity-uuid="cccccccc-1111-2222-3333-444444444444"></drupal-entity>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('node', $result[0]['entity_type']);
    $this->assertSame('cccccccc-1111-2222-3333-444444444444', $result[0]['uuid']);
  }

  /**
   * Attribute order within an embed tag does not matter.
   *
   * The walker reads each attribute independently from the tag's
   * attribute block.
   */
  public function testAttributeOrderIsIrrelevant(): void {
    $html1 = '<drupal-media data-entity-uuid="dddddddd-1111-2222-3333-444444444444" data-entity-type="media"></drupal-media>';
    $html2 = '<drupal-media data-align="center" data-entity-type="media" data-caption="hello" data-entity-uuid="dddddddd-1111-2222-3333-444444444444"></drupal-media>';
    foreach ([$html1, $html2] as $variant) {
      $r = $this->walker->extractEmbeds($variant);
      $this->assertCount(1, $r);
      $this->assertSame('media', $r[0]['entity_type']);
      $this->assertSame('dddddddd-1111-2222-3333-444444444444', $r[0]['uuid']);
    }
  }

  /**
   * Single-quoted attribute values are tolerated.
   *
   * Rare but possible when content is pasted from non-Drupal editors.
   */
  public function testSingleQuotedAttributesAreAccepted(): void {
    $html = "<drupal-media data-entity-type='media' data-entity-uuid='eeeeeeee-1111-2222-3333-444444444444'></drupal-media>";
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('eeeeeeee-1111-2222-3333-444444444444', $result[0]['uuid']);
  }

  /**
   * Markup embedded in a JSON string yields clean identifiers.
   *
   * Site Studio stores its canvas in a json_values blob, so any rich
   * text inside it arrives with the attribute quotes escaped. The
   * unquoted fallback used to swallow the whole `\"media\"` run,
   * writing an entity type no storage could match and leaving every
   * embed inside a layout unresolvable at package time.
   */
  public function testJsonEscapedAttributesYieldUnescapedValues(): void {
    $html = '<drupal-media data-entity-type=\"media\" data-entity-uuid=\"a9086ace-7b2f-46f3-8bd9-2d41fa9fd643\"></drupal-media>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('media', $result[0]['entity_type']);
    $this->assertSame('a9086ace-7b2f-46f3-8bd9-2d41fa9fd643', $result[0]['uuid']);
  }

  /**
   * A JSON-escaped embed with an empty entity type is dropped.
   *
   * These existed in the wild: two edge rows whose entity type was an
   * escaped empty string.
   */
  public function testJsonEscapedEmptyEntityTypeIsSkipped(): void {
    $html = '<drupal-entity data-entity-type=\"\" data-entity-uuid=\"aaaa1111-1111-2222-3333-444444444444\"></drupal-entity>';
    $this->assertSame([], $this->walker->extractEmbeds($html));
  }

  /**
   * An identifier that survives parsing dirty is dropped, not emitted.
   *
   * Defence in depth behind the escaped-quote branch: a bad edge is
   * worse than a missing one, because it reaches the projection and
   * only surfaces later as a phantom missing dependency.
   */
  public function testMalformedIdentifiersAreNotEmitted(): void {
    $html = '<drupal-media data-entity-type=me"dia data-entity-uuid=aaaa1111-1111-2222-3333-444444444444></drupal-media>';
    $this->assertSame([], $this->walker->extractEmbeds($html));
  }

  /**
   * Multiple embeds in one text all surface.
   */
  public function testExtractsMultipleEmbedsFromOneText(): void {
    $html = '<p>Hero</p><drupal-media data-entity-type="media" data-entity-uuid="aaaa1111-1111-2222-3333-444444444444"></drupal-media><p>Body</p><drupal-media data-entity-type="media" data-entity-uuid="bbbb2222-1111-2222-3333-444444444444"></drupal-media><drupal-entity data-entity-type="node" data-entity-uuid="cccc3333-1111-2222-3333-444444444444"></drupal-entity>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(3, $result);
    $uuids = array_column($result, 'uuid');
    $this->assertContains('aaaa1111-1111-2222-3333-444444444444', $uuids);
    $this->assertContains('bbbb2222-1111-2222-3333-444444444444', $uuids);
    $this->assertContains('cccc3333-1111-2222-3333-444444444444', $uuids);
  }

  /**
   * Same UUID referenced multiple times collapses to one tuple.
   */
  public function testRepeatedEmbedsOfSameUuidDeduplicate(): void {
    $tag = '<drupal-media data-entity-type="media" data-entity-uuid="same-uuid-1111-2222-3333-444444444444"></drupal-media>';
    $html = $tag . $tag . $tag;
    $this->assertCount(1, $this->walker->extractEmbeds($html));
  }

  /**
   * Tag missing required attributes is silently skipped.
   *
   * A tag with no data-entity-uuid can't be resolved; emitting it
   * as a reference would clutter the closure walker with broken
   * targets.
   */
  public function testTagMissingRequiredAttributesIsSkipped(): void {
    $html = '<drupal-media data-entity-type="media" data-align="left"></drupal-media>';
    $this->assertSame([], $this->walker->extractEmbeds($html));
    $html2 = '<drupal-media data-entity-uuid="ffffffff-1111-2222-3333-444444444444"></drupal-media>';
    $this->assertSame([], $this->walker->extractEmbeds($html2));
  }

  /**
   * Plain text that looks like embed markup avoids false positives.
   *
   * The pre-filter on the `drupal-` substring skips most plain HTML
   * cheaply. The regex itself is anchored to the actual tag form.
   */
  public function testMentionsOfDrupalInPlainTextDontFalsePositive(): void {
    $html = '<p>I love Drupal CMS. Some say drupal-media is cool but this is just text.</p>';
    $this->assertSame([], $this->walker->extractEmbeds($html));
  }

  /**
   * UUID values are lowercased for identity consistency.
   *
   * This matches the closure-walker's identity contract. Drupal stores
   * UUIDs lowercase, but content pasted from external sources sometimes
   * has uppercase letters, so normalizing keeps deduplication correct.
   */
  public function testUuidsAreLowercased(): void {
    $html = '<drupal-media data-entity-type="media" data-entity-uuid="AAAA1111-2222-3333-4444-555555555555"></drupal-media>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('aaaa1111-2222-3333-4444-555555555555', $result[0]['uuid']);
  }

  /**
   * Tags inside attribute values do not confuse the parser.
   *
   * For example, a caption's text might contain an angle bracket; the
   * regex needs to terminate cleanly at the actual tag close.
   */
  public function testEmbedAttributeValueContainingAngleBracketDoesntBreakParser(): void {
    $html = '<drupal-media data-entity-type="media" data-entity-uuid="11111111-2222-3333-4444-555555555555" data-caption="Width &lt; 100px"></drupal-media>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
  }

  /**
   * An `<img>` stamped by editor_file_reference is an embed.
   *
   * This is the regression the widening was for. Core's
   * `editor_file_reference` filter adds the same attribute pair to plain
   * `<img>` tags when a file is inserted through CKEditor rather than the
   * media library. Keying on the tag name meant those files were missing
   * from the closure, so a promotion package silently omitted images that
   * were visible in the body.
   */
  public function testExtractsImgStampedByEditorFileReference(): void {
    $html = '<p>Text</p><img src="/sites/default/files/inline-images/chart.png" data-entity-type="file" data-entity-uuid="ffff1111-2222-3333-4444-555555555555" alt="Chart" />';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('file', $result[0]['entity_type']);
    $this->assertSame('ffff1111-2222-3333-4444-555555555555', $result[0]['uuid']);
  }

  /**
   * An `<a>` linking to an uploaded file is an embed.
   */
  public function testExtractsAnchorStampedByEditorFileReference(): void {
    $html = '<a href="/sites/default/files/report.pdf" data-entity-type="file" data-entity-uuid="dddd1111-2222-3333-4444-555555555555">Report</a>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(1, $result);
    $this->assertSame('file', $result[0]['entity_type']);
    $this->assertSame('dddd1111-2222-3333-4444-555555555555', $result[0]['uuid']);
  }

  /**
   * Ordinary markup is still ignored now that any tag can match.
   *
   * Guards the widening against the obvious failure mode: an `<img>` with
   * no entity attributes is not a dependency, and neither is the prose
   * around an embed.
   */
  public function testOrdinaryMarkupIsNotTreatedAsAnEmbed(): void {
    $html = '<p>Intro</p><img src="/themes/custom/atlas/logo.png" alt="Logo" /><a href="https://example.com">Link</a><br />';
    $this->assertSame([], $this->walker->extractEmbeds($html));
  }

  /**
   * Embeds are found across differing tag names and deduplicated by target.
   *
   * The same file referenced once as an `<img>` and once as an `<a>` is
   * one dependency, not two.
   */
  public function testMixedTagNamesDeduplicateByTarget(): void {
    $html = '<drupal-media data-entity-type="media" data-entity-uuid="aaaa1111-2222-3333-4444-555555555555"></drupal-media>'
      . '<img src="/sites/default/files/inline-images/a.png" data-entity-type="file" data-entity-uuid="bbbb2222-2222-3333-4444-555555555555" />'
      . '<a href="/sites/default/files/a.png" data-entity-type="file" data-entity-uuid="bbbb2222-2222-3333-4444-555555555555">Same file</a>';
    $result = $this->walker->extractEmbeds($html);
    $this->assertCount(2, $result);
    $uuids = array_column($result, 'uuid');
    $this->assertContains('aaaa1111-2222-3333-4444-555555555555', $uuids);
    $this->assertContains('bbbb2222-2222-3333-4444-555555555555', $uuids);
  }

  /**
   * A closing tag carrying no attributes never yields a phantom embed.
   *
   * Matching every tag rather than two named ones makes it worth pinning
   * that `</a>` and friends cannot match.
   */
  public function testClosingTagsAreNotMatched(): void {
    $html = '<a href="/x" data-entity-type="file" data-entity-uuid="cccc1111-2222-3333-4444-555555555555">Text</a>';
    $this->assertCount(1, $this->walker->extractEmbeds($html));
  }

}
