<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Unit\Import;

use Drupal\content_graph\Import\ImportPlan;
use Drupal\content_graph\Import\ImportPlanItem;
use Drupal\content_graph\Import\PlanItemStatus;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests ImportPlan / ImportPlanItem / PlanItemStatus value objects.
 */
#[Group('content_graph')]
final class ImportPlanTest extends UnitTestCase {

  /**
   * Requires a valid package, passing preflight, and no blocking items.
   */
  public function testCanApplyRequiresAllInputsClean(): void {
    $okValidation = ['valid' => TRUE, 'errors' => [], 'warnings' => []];
    $okPreflight = ['passed' => TRUE, 'findings' => []];

    $applySafePlan = new ImportPlan(
      packageUuid: 'pkg',
      items: [
        new ImportPlanItem('node', 'a', 'article', PlanItemStatus::Create),
        new ImportPlanItem('node', 'b', 'article', PlanItemStatus::SkipIdentical),
      ],
      preflight: $okPreflight,
      validation: $okValidation,
    );
    $this->assertTrue($applySafePlan->canApply());

    $blockedByItem = new ImportPlan('pkg', [
      new ImportPlanItem('node', 'a', 'article', PlanItemStatus::Create),
      new ImportPlanItem('node', 'b', 'article', PlanItemStatus::MissingBundle),
    ], $okPreflight, $okValidation);
    $this->assertFalse($blockedByItem->canApply());

    $blockedByPreflight = new ImportPlan('pkg', [], [
      'passed' => FALSE,
      'findings' => [['code' => 'missing_module', 'message' => 'x']],
    ], $okValidation);
    $this->assertFalse($blockedByPreflight->canApply());

    $blockedByValidation = new ImportPlan('pkg', [], $okPreflight, [
      'valid' => FALSE,
      'errors' => ['bad'],
      'warnings' => [],
    ]);
    $this->assertFalse($blockedByValidation->canApply());
  }

  /**
   * CountsByStatus returns sorted, accurate counts per status value.
   */
  public function testCountsByStatusAggregatesItems(): void {
    $plan = new ImportPlan('pkg', [
      new ImportPlanItem('node', 'a', 'article', PlanItemStatus::Create),
      new ImportPlanItem('node', 'b', 'article', PlanItemStatus::Create),
      new ImportPlanItem('node', 'c', 'article', PlanItemStatus::SkipIdentical),
      new ImportPlanItem('user', 'd', 'user', PlanItemStatus::CreateRevision),
    ], ['passed' => TRUE, 'findings' => []], ['valid' => TRUE, 'errors' => [], 'warnings' => []]);

    $this->assertSame([
      'create' => 2,
      'create_revision' => 1,
      'skip_identical' => 1,
    ], $plan->countsByStatus());
  }

  /**
   * Status isBlocking() correctly classifies each enum case.
   */
  public function testStatusBlockingClassification(): void {
    foreach (PlanItemStatus::applySafe() as $status) {
      $this->assertFalse($status->isBlocking(), $status->value . ' must not block apply');
    }
    foreach ([
      PlanItemStatus::Conflict,
      PlanItemStatus::MissingBundle,
      PlanItemStatus::MissingField,
      PlanItemStatus::FieldTypeMismatch,
      PlanItemStatus::MissingModule,
      PlanItemStatus::MissingDependency,
      PlanItemStatus::UnsupportedEntityType,
      PlanItemStatus::AssetMissing,
      PlanItemStatus::Blocked,
    ] as $blocking) {
      $this->assertTrue($blocking->isBlocking(), $blocking->value . ' must block apply');
    }
  }

}
