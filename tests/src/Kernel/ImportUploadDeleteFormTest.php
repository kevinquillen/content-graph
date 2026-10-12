<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel;

use Drupal\content_graph\Form\ContentGraphImportForm;
use Drupal\content_graph\Form\ImportUploadDeleteForm;
use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests that deleting a staged upload takes a confirmed, token-bearing POST.
 *
 * The delete route used to delete on GET, so a link, an image tag or a
 * browser prefetch pointed at it deleted the file through the operator's
 * session. Rendering the page must now change nothing, and only a
 * submission of the confirm form, which carries Drupal's form token,
 * deletes.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ImportUploadDeleteFormTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'file',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);

    $this->createUser();
    $this->setCurrentUser($this->createUser(['apply content graph imports']));
  }

  /**
   * The route is served by the confirm form, not a controller action.
   */
  public function testRouteIsTheConfirmForm(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('content_graph.import_upload_delete');

    $this->assertSame('\\' . ImportUploadDeleteForm::class, $route->getDefault('_form'));
    $this->assertNull($route->getDefault('_controller'));
  }

  /**
   * Requesting the page shows a confirmation and deletes nothing.
   */
  public function testRenderingTheConfirmationDeletesNothing(): void {
    $upload = $this->createFile(ContentGraphImportForm::UPLOAD_BASE_URI . '/package.zip');

    $form = $this->container->get('form_builder')->getForm(ImportUploadDeleteForm::class, (int) $upload->id());

    $this->assertNotNull(File::load($upload->id()), 'Building the confirmation must not delete the upload.');
    $this->assertStringContainsString('package.zip', (string) $form['#title']);
    $this->assertArrayHasKey('form_token', $form, 'The form must carry a CSRF token for an authenticated operator.');
  }

  /**
   * Submitting the confirmation deletes the upload and says so.
   */
  public function testSubmittingTheConfirmationDeletes(): void {
    $upload = $this->createFile(ContentGraphImportForm::UPLOAD_BASE_URI . '/package.zip');

    $state = (new FormState())->addBuildInfo('args', [(int) $upload->id()]);
    $this->container->get('form_builder')->submitForm(ImportUploadDeleteForm::class, $state);

    $this->assertSame([], $state->getErrors());
    $this->assertNull(File::load($upload->id()));
    $messages = $this->container->get('messenger')->messagesByType('status');
    $this->assertSame('Deleted upload <em class="placeholder">package.zip</em>.', (string) reset($messages));
  }

  /**
   * A file outside the upload directory is not found, and survives.
   *
   * The fid is numeric and comes from the URL, so without this it would
   * reach any managed file on the site.
   */
  public function testFileOutsideTheUploadDirectoryIsRefused(): void {
    $unrelated = $this->createFile('public://report.pdf');
    $lookalike = $this->createFile(ContentGraphImportForm::UPLOAD_BASE_URI . '-elsewhere/package.zip');

    foreach ([$unrelated, $lookalike] as $file) {
      $state = (new FormState())->addBuildInfo('args', [(int) $file->id()]);
      try {
        $this->container->get('form_builder')->submitForm(ImportUploadDeleteForm::class, $state);
        $this->fail(sprintf('The form accepted %s.', $file->getFileUri()));
      }
      catch (NotFoundHttpException) {
        $this->assertNotNull(File::load($file->id()), sprintf('%s must survive.', $file->getFileUri()));
      }
    }
  }

  /**
   * Creates a managed file record at the given URI.
   */
  private function createFile(string $uri): FileInterface {
    $file = File::create(['uri' => $uri, 'filename' => basename($uri), 'status' => 1]);
    $file->save();

    return $file;
  }

}
