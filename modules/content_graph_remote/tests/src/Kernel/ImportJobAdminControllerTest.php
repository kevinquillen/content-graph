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
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
    // The listing resolves received_by_uid to an account label, so the
    // user schema has to exist even though these tests seed no users.
    $this->installEntitySchema('user');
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
   * A job that skipped everything explains itself.
   *
   * This is the case the listing cannot answer and the one people report
   * as a bug: the import completed, nothing appeared, and from the outside
   * that is indistinguishable from an import that did nothing. The
   * per-entity table is where the difference lives.
   */
  public function testDetailPageExplainsSkippedEntities(): void {
    $uuid = $this->seedQueued();
    $this->store->markProcessing($uuid);
    $this->store->markComplete($uuid, [
      'counts' => ['skipped' => 1],
      'items' => [
        [
          'entity_type' => 'node',
          'uuid' => '11111111-1111-1111-1111-111111111111',
          'status' => 'skip_absent_deletion',
          'success' => TRUE,
          'entity_id' => NULL,
          'error' => 'Deleted at the source and never present on this target, so there is nothing to delete.',
          'warnings' => [],
        ],
      ],
    ]);

    $html = $this->renderDetail($uuid);

    $this->assertStringContainsString('Per-entity outcome', $html);
    $this->assertStringContainsString('skip_absent_deletion', $html);
    $this->assertStringContainsString(
      'never present on this target',
      $html,
      'The reason has to be on the page, or the operator is back on the CLI.',
    );
  }

  /**
   * A failed job shows its abort reason and whether it rolled back.
   *
   * Whether the writes were kept decides if anything needs undoing by
   * hand, so it is stated rather than implied.
   */
  public function testDetailPageShowsAbortReasonAndRollback(): void {
    $uuid = $this->seedQueued();
    $this->store->markProcessing($uuid);
    $this->store->markFailed(
      $uuid,
      ImportJobFailureKind::ApplyError,
      ['abort_reason' => 'Missing payload aborted apply.', 'rolled_back' => TRUE],
      'apply error',
    );

    $html = $this->renderDetail($uuid);

    $this->assertStringContainsString('Missing payload aborted apply.', $html);
    $this->assertStringContainsString('apply_error', $html);
    $this->assertStringContainsString('no content from this package was kept', strtolower($html));
  }

  /**
   * A refused package explains which entities blocked it, and how.
   *
   * A blocked apply writes nothing, so the per-entity table is empty and
   * the abort reason names only the first offender. Without the blocking
   * plan items the page can say a package was refused and nothing more —
   * which is the state that made conflicts read as rigid rather than
   * informative.
   */
  public function testDetailPageExplainsBlockingItems(): void {
    $uuid = $this->seedQueued();
    $this->store->markProcessing($uuid);
    $this->store->markFailed(
      $uuid,
      ImportJobFailureKind::PreflightFailed,
      [
        'abort_reason' => '1 plan item(s) carry blocking status.',
        'items' => [],
        'blocked_items' => [
          [
            'entity_type' => 'node',
            'uuid' => '11111111-1111-1111-1111-111111111111',
            'status' => 'conflict',
            'reason' => 'Target has been edited since the last import.',
            'detail' => [
              'diff' => [
                [
                  'field' => 'title',
                  'kind' => 'changed',
                  'packaged' => 'from the package',
                  'target' => 'edited here',
                  'affects_hash' => TRUE,
                  'redacted' => FALSE,
                ],
                [
                  'field' => 'changed',
                  'kind' => 'changed',
                  'packaged' => '111',
                  'target' => '222',
                  'affects_hash' => FALSE,
                  'redacted' => FALSE,
                ],
              ],
            ],
          ],
        ],
      ],
      'blocked',
    );

    $html = $this->renderDetail($uuid);

    $this->assertStringContainsString('Why it was refused', $html);
    $this->assertStringContainsString('conflict', $html);
    $this->assertStringContainsString(
      'from the package',
      $html,
      'The incoming value has to be on the page.',
    );
    $this->assertStringContainsString('edited here', $html, 'And the one it would replace.');
    $this->assertStringContainsString(
      'not part of the comparison',
      $html,
      'A difference outside the hash is marked, so a timestamp does not read as the cause.',
    );
  }

  /**
   * An unknown job uuid is a 404, not an empty page.
   */
  public function testUnknownJobIsNotFound(): void {
    $this->expectException(NotFoundHttpException::class);
    $this->controller->viewJob('99999999-9999-9999-9999-999999999999');
  }

  /**
   * Helper: renders one job's detail page.
   */
  private function renderDetail(string $jobUuid): string {
    // Assigned first: renderInIsolation() takes its build by reference.
    $build = $this->controller->viewJob($jobUuid);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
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
