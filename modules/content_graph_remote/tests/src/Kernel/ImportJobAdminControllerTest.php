<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_remote\Kernel;

use Drupal\content_graph\Import\Async\ImportJobFailureKind;
use Drupal\content_graph\Import\Async\ImportJobStoreInterface;
use Drupal\content_graph_remote\Controller\ImportJobAdminController;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Covers the import log listing.
 *
 * This page exists to answer one question — "the promotion did not show
 * up, what happened" — for someone who cannot run Drush. So the assertions
 * are about whether the answer is actually on the page: that a failure
 * shows its reason and not just its stage, and that the status tabs narrow
 * to what they claim.
 */
#[Group('content_graph_remote')]
#[RunTestsInSeparateProcesses]
final class ImportJobAdminControllerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_remote',
    'system',
    'user',
  ];

  /**
   * The controller under test.
   */
  private ImportJobAdminController $controller;

  /**
   * Store used to seed job rows.
   */
  private ImportJobStoreInterface $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph', ['content_graph_import_job']);
    $this->store = $this->container->get(ImportJobStoreInterface::class);
    $this->controller = ImportJobAdminController::create($this->container);
  }

  /**
   * A failure shows why it failed, not only which stage refused.
   *
   * The failure kind alone ("preflight_failed") names the stage and
   * nothing else, which leaves the reader back on the command line — the
   * exact situation this page exists to remove.
   */
  public function testFailedJobShowsItsReason(): void {
    $this->seedFailed('Structural preflight blocked: missing_field deleted on node.article');

    $html = $this->renderListing();

    $this->assertStringContainsString('preflight_failed', $html, 'The stage that refused.');
    $this->assertStringContainsString(
      'missing_field deleted on node.article',
      $html,
      'And the reason, which is the part worth keeping the log for.',
    );
  }

  /**
   * A completed job shows what it wrote rather than repeating its status.
   */
  public function testCompletedJobShowsWhatItApplied(): void {
    $this->seedCompleted(['created' => 3, 'updated' => 1, 'skipped' => 0]);

    $html = $this->renderListing();

    $this->assertStringContainsString('created: 3', $html);
    $this->assertStringContainsString('updated: 1', $html);
    $this->assertStringNotContainsString(
      'skipped: 0',
      $html,
      'Zero counts are noise; they push the useful numbers off the row.',
    );
  }

  /**
   * A status tab narrows to that status.
   */
  public function testStatusTabFilters(): void {
    $this->seedFailed('nope');
    $this->seedCompleted(['created' => 1]);

    $failedHtml = $this->renderListing('failed');
    $this->assertStringContainsString('preflight_failed', $failedHtml);
    $this->assertStringNotContainsString('created: 1', $failedHtml);

    $completedHtml = $this->renderListing('completed');
    $this->assertStringContainsString('created: 1', $completedHtml);
    $this->assertStringNotContainsString('preflight_failed', $completedHtml);
  }

  /**
   * An empty tab says so, and says which kind of empty it is.
   *
   * "No imports with that status" and "nothing has ever been imported"
   * look identical in a bare table and mean very different things when
   * someone is chasing a missing promotion.
   */
  public function testEmptyStatesAreDistinguished(): void {
    $this->assertStringContainsString(
      'No content packages have been imported',
      $this->renderListing(),
      'An empty site says nothing has arrived.',
    );

    $this->seedCompleted(['created' => 1]);
    $this->assertStringContainsString(
      'No imports with that status',
      $this->renderListing('failed'),
      'An empty tab says only that tab is empty.',
    );
  }

  /**
   * Helper: renders the listing, optionally filtered.
   */
  private function renderListing(?string $status = NULL): string {
    $build = $this->controller->listJobs(
      Request::create('/admin/content/content-graph/import-log'),
      $status,
    );
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Helper: seeds a failed job carrying an abort reason.
   */
  private function seedFailed(string $reason): void {
    $uuid = $this->seedQueued();
    $this->store->markProcessing($uuid);
    $this->store->markFailed(
      $uuid,
      ImportJobFailureKind::PreflightFailed,
      ['abort_reason' => $reason],
      'preflight blocked',
    );
  }

  /**
   * Helper: seeds a completed job with apply counts.
   */
  private function seedCompleted(array $counts): void {
    $uuid = $this->seedQueued();
    $this->store->markProcessing($uuid);
    $this->store->markComplete($uuid, ['counts' => $counts]);
  }

  /**
   * Helper: seeds a queued job and returns its uuid.
   */
  private function seedQueued(): string {
    $uuid = $this->container->get('uuid')->generate();
    $this->store->createOrReturnExisting(
      $uuid,
      'private://' . $uuid . '.zip',
      2048,
      str_repeat('a', 64),
      NULL,
      TRUE,
      NULL,
      1,
      NULL,
    );
    return $uuid;
  }

}
