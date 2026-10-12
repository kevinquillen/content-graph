<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms, then deletes, one staged import upload.
 *
 * Deletion used to happen on a plain GET of the delete URL, so anything
 * that could make an operator's browser request it, such as a link, an
 * image tag or a prefetch, deleted the file with no confirmation and no
 * CSRF check. As a form it deletes only on a POST carrying the form's
 * token.
 *
 * Only files under ContentGraphImportForm::UPLOAD_BASE_URI qualify. The
 * route's numeric fid would otherwise reach any managed file on the site.
 */
final class ImportUploadDeleteForm extends ConfirmFormBase {

  /**
   * The upload being deleted, resolved in buildForm().
   */
  protected ?FileInterface $file = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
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
    return 'content_graph_import_upload_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $fid = NULL): array {
    $this->file = $this->loadUpload((int) $fid);

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the upload %name?', ['%name' => $this->file?->getFilename() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete');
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
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $file = $this->file;
    if ($file === NULL) {
      return;
    }

    $name = $file->getFilename();
    $file->delete();

    $this->messenger()->addStatus($this->t('Deleted upload %name.', ['%name' => $name]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Loads a managed file, refusing anything outside the upload directory.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   When the file does not exist or is not an import upload.
   */
  private function loadUpload(int $fid): FileInterface {
    $file = $fid > 0 ? $this->entityTypeManager->getStorage('file')->load($fid) : NULL;
    if (!$file instanceof FileInterface || !str_starts_with((string) $file->getFileUri(), ContentGraphImportForm::UPLOAD_BASE_URI . '/')) {
      throw new NotFoundHttpException();
    }

    return $file;
  }

}
