<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\content_graph_staging\Dispatch\DispatchLogInterface;
use Drupal\content_graph_staging\Dispatch\StagingDispatcherInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms a re-dispatch of a previously failed (or successful) push.
 *
 * Reads the original row's roots_json + destination_id + note and
 * calls StagingDispatcher.dispatch with the same arguments. The new
 * attempt gets its own log row — the original row is never modified.
 *
 * Available for ANY recorded dispatch, not just failed ones — the
 * operator may legitimately want to re-push a successful dispatch
 * (e.g. content shifted on source between the original push and
 * the retry, and they want the latest snapshot at the destination).
 */
final class RetryDispatchForm extends ConfirmFormBase {

  /**
   * The loaded dispatch log row, or NULL until loadRow() runs.
   *
   * @var array<string, mixed>|null
   */
  private ?array $row = NULL;

  /**
   * The dispatch log row id being retried.
   *
   * @var int
   */
  private int $dispatchId = 0;

  public function __construct(
    private readonly DispatchLogInterface $dispatchLog,
    private readonly StagingDispatcherInterface $dispatcher,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(DispatchLogInterface::class),
      $container->get(StagingDispatcherInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_staging_retry_dispatch_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Retry dispatch #@id?', ['@id' => $this->dispatchId]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    $this->loadRow();
    return $this->t(
      'Re-builds a fresh package from the original @count root(s) and pushes it to @dest. The previous attempt is unchanged; a new log row is written for this retry.',
      [
        '@count' => (int) ($this->row['root_count'] ?? 0),
        '@dest' => (string) ($this->row['destination_id'] ?? ''),
      ],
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
    return $this->t('Retry');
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
    $rootsJson = (string) ($this->row['roots_json'] ?? '');
    $roots = $rootsJson !== '' ? json_decode($rootsJson, TRUE) : NULL;
    if (!is_array($roots) || $roots === []) {
      $this->messenger()->addError($this->t('Original roots are unavailable; cannot retry. Re-select the source rows manually.'));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    $destinationId = (string) ($this->row['destination_id'] ?? '');
    $note = isset($this->row['note']) && $this->row['note'] !== ''
      ? '[retry of #' . $this->dispatchId . '] ' . (string) $this->row['note']
      : '[retry of #' . $this->dispatchId . ']';

    try {
      $result = $this->dispatcher->dispatch($roots, $destinationId, $note);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->messenger()->addError($this->t('Retry failed before push: @msg', ['@msg' => $e->getMessage()]));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    if (!$result->isSuccess()) {
      $this->messenger()->addError($this->t('Retry push failed: @err', ['@err' => $result->error ?? 'unknown']));
    }
    else {
      $this->messenger()->addStatus($this->t('Retry succeeded. Remote job: @job.', ['@job' => $result->remoteJobUuid]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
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
