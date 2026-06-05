<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirm form for deleting a pending import upload.
 *
 * Replaces the previous GET controller path (Codex finding #3) —
 * state-changing requests must be POST + CSRF-protected, and
 * `ConfirmFormBase` is Drupal core's canonical way to give the
 * operator a "you sure?" page that satisfies both requirements.
 *
 * Scope-limiting check (the URI must live under
 * `ContentGraphImportForm::UPLOAD_BASE_URI`) is preserved from the
 * old controller: defense in depth in case an operator pastes an
 * arbitrary fid into the URL.
 */
final class ImportUploadDeleteConfirmForm extends ConfirmFormBase {

  /**
   * The file being deleted, loaded in buildForm() and reused on submit.
   */
  private ?FileInterface $file = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_import_upload_delete_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $fid = NULL): array {
    if ($fid === NULL) {
      throw new NotFoundHttpException();
    }
    $loaded = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$loaded instanceof FileInterface) {
      throw new NotFoundHttpException();
    }
    if (!str_starts_with((string) $loaded->getFileUri(), ContentGraphImportForm::UPLOAD_BASE_URI . '/')) {
      // Refuse — the fid points to a file outside the upload base.
      // Same shape as "not found" so a probing caller can't
      // distinguish "wrong file" from "unrelated file."
      throw new NotFoundHttpException();
    }
    $this->file = $loaded;
    $form_state->set('fid', $fid);
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    $name = $this->file !== NULL ? $this->file->getFilename() : '';
    return $this->t('Delete pending import upload @name?', ['@name' => $name]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('This permanently removes the staged upload. The action cannot be undone — a fresh upload will be required to import this package.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('content_graph.import_upload_dashboard');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('Delete upload');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = (int) $form_state->get('fid');
    // Re-load + re-check on submit — buildForm() ran on a previous
    // request, the file could have been deleted by another operator
    // in the meantime. Same scope check fires here.
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof FileInterface) {
      $this->messenger()->addWarning($this->t('Upload was already removed.'));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    if (!str_starts_with((string) $file->getFileUri(), ContentGraphImportForm::UPLOAD_BASE_URI . '/')) {
      $this->messenger()->addError($this->t('Refused: file is not an import upload.'));
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    $name = $file->getFilename();
    $file->delete();
    $this->messenger()->addStatus($this->t('Deleted upload @name.', ['@name' => $name]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
