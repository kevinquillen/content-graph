<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph_staging\Form\CancelDispatchForm;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tests that cancelling a protected destination's job needs its permission.
 *
 * Sending to or previewing a protected destination required `dispatch to
 * protected destinations`, but the cancel route required only the basic
 * send permission and the form never looked at the destination, so any
 * sender could cancel a queued production import. Each check is asserted
 * both ways, so a gate that refused everyone would fail too.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class CancelDispatchAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'key',
    'trash',
    'views',
    'views_bulk_operations',
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * Dispatch log row ids, keyed by destination id.
   *
   * @var array<string, int>
   */
  private array $dispatchIds = [];

  /**
   * The stub remote client, recording cancel calls.
   */
  private StubAsyncRemoteImportClient $client;

  /**
   * Holds the basic send permission only.
   */
  private AccountInterface $sender;

  /**
   * Also holds the protected-destination permission.
   */
  private AccountInterface $releaseManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installConfig(['key', 'content_graph_staging', 'system']);
    $this->installEntitySchema('user');

    Key::create([
      'id' => 'stg_pwd',
      'label' => 'Staging password',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'secret-pw'],
    ])->save();
    foreach (['staging' => FALSE, 'production' => TRUE] as $id => $protected) {
      StagingDestination::create([
        'id' => $id,
        'label' => ucfirst($id),
        'base_url' => 'https://' . $id . '.example.com',
        'auth_username' => 'editor',
        'key_id' => 'stg_pwd',
        'timeout_seconds' => 30,
        'protected' => $protected,
      ])->save();
      $this->dispatchIds[$id] = (int) $this->container->get('database')->insert('content_graph_staging_dispatch')
        ->fields([
          'dispatched_at' => 1785440563,
          'destination_id' => $id,
          'remote_job_uuid' => 'job-' . $id,
          'status_token' => 'tok-' . $id,
          'status' => 'sent',
        ])
        ->execute();
    }
    $this->assertTrue(StagingDestination::load('production')->isProtected(), 'Precondition: production is protected.');

    $this->client = new StubAsyncRemoteImportClient();
    $this->container->set('content_graph.import.async.remote_client', $this->client);
    $this->container->set(AsyncRemoteImportClientInterface::class, $this->client);

    // User 1 is a superuser and would pass every check for the wrong reason.
    $this->createUser();
    $this->sender = $this->createUser(['send content graph to staging']);
    $this->releaseManager = $this->createUser(['send content graph to staging', 'dispatch to protected destinations']);
  }

  /**
   * The route refuses a basic sender on a protected destination only.
   */
  public function testRouteAccess(): void {
    $this->assertFalse($this->canReachCancel($this->sender, 'production'));
    $this->assertTrue($this->canReachCancel($this->sender, 'staging'));
    $this->assertTrue($this->canReachCancel($this->releaseManager, 'production'));
  }

  /**
   * Submitting directly is refused too, and nothing reaches the remote.
   */
  public function testSubmitIsRefusedWithoutThePermission(): void {
    $this->setCurrentUser($this->sender);

    try {
      $this->submit('production');
      $this->fail('A basic sender cancelled a protected job.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame([], $this->client->cancelledJobs);
    }
  }

  /**
   * With the permission, the cancel goes through to the remote.
   */
  public function testSubmitCancelsWithThePermission(): void {
    $this->setCurrentUser($this->releaseManager);

    $this->submit('production');

    $this->assertSame(['job-production'], $this->client->cancelledJobs);
  }

  /**
   * The dispatch log offers Cancel only where the route would allow it.
   */
  public function testDispatchLogHidesTheUnavailableCancelLink(): void {
    $this->assertSame(['staging'], $this->cancelLinksSeenBy($this->sender));
    $this->assertEqualsCanonicalizing(['staging', 'production'], $this->cancelLinksSeenBy($this->releaseManager));
  }

  /**
   * Returns whether the account passes the cancel route's access checks.
   */
  private function canReachCancel(AccountInterface $account, string $destination): bool {
    return $this->container->get('access_manager')->checkNamedRoute(
      'content_graph_staging.dispatch_cancel',
      ['dispatch_id' => $this->dispatchIds[$destination]],
      $account,
    );
  }

  /**
   * Submits the cancel form for a destination's dispatch row.
   */
  private function submit(string $destination): void {
    $state = (new FormState())->addBuildInfo('args', [$this->dispatchIds[$destination]]);
    $this->container->get('form_builder')->submitForm(CancelDispatchForm::class, $state);
  }

  /**
   * Returns the destinations whose rows show a Cancel link to the account.
   */
  private function cancelLinksSeenBy(AccountInterface $account): array {
    $this->setCurrentUser($account);
    $build = $this->container->get('controller_resolver')
      ->getControllerFromDefinition('\Drupal\content_graph_staging\Controller\DispatchLogController::listDispatches')();
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $seen = [];
    foreach ($this->dispatchIds as $destination => $id) {
      if (str_contains($html, '/dispatches/' . $id . '/cancel')) {
        $seen[] = $destination;
      }
    }

    return $seen;
  }

}
