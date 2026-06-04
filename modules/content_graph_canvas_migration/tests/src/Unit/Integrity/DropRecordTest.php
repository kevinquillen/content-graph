<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_canvas_migration\Unit\Integrity;

use Drupal\content_graph_canvas_migration\Integrity\DropRecord;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Drupal\content_graph_canvas_migration\Integrity\DropRecord
 */
#[Group('content_graph_canvas_migration')]
final class DropRecordTest extends TestCase {

  /**
   * Stable signature for the same source componentId across calls.
   * Acknowledging "cpt_legacy" once covers every instance of it.
   */
  public function testUnmappedInstanceSignatureIsStablePerComponent(): void {
    $a = DropRecord::signatureForUnmappedInstance('cpt_legacy');
    $b = DropRecord::signatureForUnmappedInstance('cpt_legacy');
    $this->assertSame($a, $b);
    $this->assertStringStartsWith('unmapped_instance:', $a);
  }

  /**
   * Different source components yield different signatures.
   */
  public function testUnmappedInstanceSignatureDifferentiatesComponents(): void {
    $a = DropRecord::signatureForUnmappedInstance('cpt_legacy_a');
    $b = DropRecord::signatureForUnmappedInstance('cpt_legacy_b');
    $this->assertNotSame($a, $b);
  }

  public function testDescendantOfUnmappedSignatureUsesItsOwnKind(): void {
    $sig = DropRecord::signatureForDescendantOfUnmapped('cpt_child');
    $this->assertStringStartsWith('descendant_of_unmapped:', $sig);
  }

  /**
   * Dropped-field signature is two-part: same field uuid on
   * different components must NOT collide.
   */
  public function testDroppedFieldSignatureIncludesBothComponentAndField(): void {
    $a = DropRecord::signatureForDroppedField('cpt_hero', 'fld-1');
    $b = DropRecord::signatureForDroppedField('cpt_card', 'fld-1');
    $this->assertNotSame($a, $b);
  }

  /**
   * Free-form warning text gets hashed; same text → same signature.
   */
  public function testTreeWarningSignatureIsDeterministicForSameText(): void {
    $text = 'Dropzone abc-xyz under instance def-uvw has no slot_mapping entry';
    $a = DropRecord::signatureForTreeWarning($text);
    $b = DropRecord::signatureForTreeWarning($text);
    $this->assertSame($a, $b);
    $this->assertStringStartsWith('tree_warning:', $a);
  }

  public function testTranslatorWarningSignatureHasOwnKind(): void {
    $sig = DropRecord::signatureForTranslatorWarning('Deferred link reference');
    $this->assertStringStartsWith('translator_warning:', $sig);
  }

  /**
   * withAcknowledgement returns a new instance (immutability) and
   * preserves all other fields.
   */
  public function testWithAcknowledgementReturnsCloneWithFlagSet(): void {
    $drop = new DropRecord(
      kind: DropRecord::KIND_DROPPED_FIELD,
      identifier: 'field:inst:fld',
      reason: 'no_mapping',
      signature: 'dropped_field:cpt:fld',
      acknowledged: FALSE,
    );
    $acked = $drop->withAcknowledgement();
    $this->assertFalse($drop->acknowledged);
    $this->assertTrue($acked->acknowledged);
    $this->assertSame($drop->kind, $acked->kind);
    $this->assertSame($drop->identifier, $acked->identifier);
    $this->assertSame($drop->reason, $acked->reason);
    $this->assertSame($drop->signature, $acked->signature);
  }

}
