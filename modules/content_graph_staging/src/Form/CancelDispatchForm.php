<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\content_graph\Import\Async\AsyncRemoteImportClientInterface;
use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\content_graph_staging\Entity\StagingDestination;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\key\KeyRepositoryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms cancellation of a remote import job.
 *
 * Driven from the source-side dispatch listing. The remote's DELETE
 * /content-graph/import-job/{uuid} requires both the stored
 * status_token (constant-time compared) AND basic auth.
 * We pull token from the dispatch row and credentials from the
 * destination's Key reference, same path the dispatcher uses.
 *
 * Cancellation only succeeds for jobs the remote still has queued.
 * If the worker has already started processing, the remote returns
 * 409 not_cancellable and we surface that inline — we don't pretend
 * we can stop work in progress.
 *
 * Cancelling a job on a protected destination needs the same
 * `dispatch to protected destinations` permission as sending to it, or a
 * holder of the basic send permission could cancel a queued production
 * import they could never have created. Enforced on the route through
 * access(), so the router refuses it and the dispatch log can hide the
 * link, and again on submit against the row as it is then.
 */
final class CancelDispatchForm extends ConfirmFormBase {

  /**
   * The loaded dispatch log row, or NULL until loadRow() runs.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $row = NULL;

  /**
   * The dispatch log row id being cancelled.
   *
   * @var int
   */
  protected int $dispatchId = 0;

  public function __construct(
    protected DispatchLogInterface $dispatchLog,
    protected AsyncRemoteImportClientInterface $remoteClient,
    protected KeyRepositoryInterface $keyRepository,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(DispatchLogInterface::class),
      $container->get(AsyncRemoteImportClientInterface::class),
      $container->get('key.repository'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_staging_cancel_dispatch_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Cancel remote job for dispatch #@id?', ['@id' => $this->dispatchId]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    $this->loadRow();
    return $this->t(
      'Calls DELETE on @url. Only queued jobs can be cancelled — if the worker has already started, this returns 409 not_cancellable and the dispatch continues.',
      ['@url' => (string) ($this->row['status_url'] ?? 'remote job endpoint')],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('content_graph_staging.dispatch_log');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Cancel remote job');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $dispatch_id = 0): array {
    $this->dispatchId = $dispatch_id;
    $this->loadRow();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->loadRow();
    if (!$this->access($this->currentUser(), $this->dispatchId)->isAllowed()) {
      throw new AccessDeniedHttpException();
    }

    $row = $this->row;
    $jobUuid = (string) ($row['remote_job_uuid'] ?? '');
    $statusToken = (string) ($row['status_token'] ?? '');
    $destinationId = (string) ($row['destination_id'] ?? '');

    if ($jobUuid === '' || $statusToken === '') {
      $this->messenger()->addError($this->t('No remote job UUID + token on dispatch #@id — nothing to cancel.', ['@id' => $this->dispatchId]));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    $destination = StagingDestination::load($destinationId);
    if ($destination === NULL) {
      $this->messenger()->addError($this->t('Destination "@id" no longer exists; cannot reach the remote.', ['@id' => $destinationId]));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    $key = $this->keyRepository->getKey($destination->getKeyId());
    $password = $key !== NULL ? (string) $key->getKeyValue() : '';
    if ($password === '') {
      $this->messenger()->addError($this->t('Key "@id" resolved empty; cannot authenticate the cancel call.', ['@id' => $destination->getKeyId()]));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }

    try {
      $response = $this->remoteClient->cancelJob(
        $destination->getBaseUrl(),
        $jobUuid,
        $statusToken,
        $destination->getAuthUsername(),
        $password,
      );
    }
    catch (\Throwable $e) {
      // 409 not_cancellable comes through here as a RuntimeException;
      // surface verbatim so the operator sees "job already processing"
      // rather than a generic failure.
      $this->messenger()->addError($this->t('Cancel failed: @msg', ['@msg' => $e->getMessage()]));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }

    $status = is_array($response) ? (string) ($response['status'] ?? '') : '';
    if ($status === 'cancelled') {
      $this->messenger()->addStatus($this->t('Remote job @uuid cancelled.', ['@uuid' => $jobUuid]));
    }
    else {
      $this->messenger()->addStatus($this->t('Remote responded: @body', ['@body' => json_encode($response)]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Route access: a protected destination's jobs need the protected permission.
   *
   * A missing row or destination is allowed here and answered by the form
   * itself, which reports each case.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account asking to cancel.
   * @param int $dispatch_id
   *   The dispatch log row id from the route.
   */
  public function access(AccountInterface $account, int $dispatch_id): AccessResultInterface {
    $row = $this->dispatchLog->load($dispatch_id);
    $destination = $row === NULL ? NULL : StagingDestination::load((string) ($row['destination_id'] ?? ''));
    $protected = $destination !== NULL && $destination->isProtected();

    return AccessResult::allowedIf(!$protected || $account->hasPermission('dispatch to protected destinations'))
      ->cachePerPermissions()
      ->setCacheMaxAge(0);
  }

  /**
   * Loads and caches the dispatch row for the current dispatch id.
   */
  private function loadRow(): void {
    if ($this->row !== NULL) {
      return;
    }
    $row = $this->dispatchLog->load($this->dispatchId);
    if ($row === NULL) {
      throw new NotFoundHttpException();
    }
    $this->row = $row;
  }

}
