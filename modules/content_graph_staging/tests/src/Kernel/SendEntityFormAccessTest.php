<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph_staging\Form\SendEntityForm;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Verifies SendEntityForm refuses to render an entity's label to a
 * caller who lacks view-access on that entity — Codex finding #5.
 *
 * The dispatcher's existing `assertRootAccess()` blocks the actual
 * send, but the form summary previously rendered the label during
 * buildForm() before any access check fired. A user with the send
 * permission could probe known/guessed UUIDs to harvest labels of
 * entities they couldn't otherwise see.
 */
#[Group('content_graph_staging')]
final class SendEntityFormAccessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'key',
    'content_graph',
    'content_graph_staging',
  ];

  private string $publishedUuid = '';

  private string $unpublishedUuid = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('content_graph_staging', ['content_graph_staging_dispatch']);
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('node_type');

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // uid 1 to author the content; switched away from before each
    // access-check assertion.
    User::create(['name' => 'admin', 'uid' => 1])->save();

    $published = Node::create(['type' => 'page', 'title' => 'Public Title', 'status' => 1]);
    $published->save();
    $this->publishedUuid = (string) $published->uuid();

    $unpublished = Node::create(['type' => 'page', 'title' => 'Secret Title', 'status' => 0]);
    $unpublished->save();
    $this->unpublishedUuid = (string) $unpublished->uuid();
  }

  /**
   * Anonymous user has no view access on an unpublished node, so the
   * form must 404 — never returning a render array that exposes the
   * "Secret Title" label.
   */
  public function testUnviewableEntityReturnsNotFoundWithoutLeakingLabel(): void {
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $form = $this->createFormController();
    $formState = new FormState();

    try {
      $form->buildForm([], $formState, 'node', $this->unpublishedUuid);
      $this->fail('Expected NotFoundHttpException when caller lacks view access.');
    }
    catch (NotFoundHttpException) {
      // Expected — and crucially, no render array containing the
      // unpublished node's title was constructed.
      $this->addToAssertionCount(1);
    }
  }

  /**
   * Sanity check the inverse: with view access, the form renders and
   * the published label is present. Guards against the access check
   * being too aggressive (false-positive 404s).
   */
  public function testViewableEntityRendersForm(): void {
    // uid 1 has bypass access; the form should build.
    $this->container->get('current_user')->setAccount(User::load(1));

    $form = $this->createFormController();
    $formState = new FormState();
    $built = $form->buildForm([], $formState, 'node', $this->publishedUuid);

    $this->assertIsArray($built);
    $this->assertArrayHasKey('summary', $built);
    $this->assertStringContainsString('Public Title', (string) $built['summary']['#markup']);
  }

  /**
   * Unknown UUIDs continue to 404 (regression guard — the new access
   * check must not break the existing "uuid does not exist" path).
   * Same response shape as the access-denied case, so a probing
   * caller can't distinguish "no entity" from "entity hidden."
   */
  public function testMissingUuidReturnsNotFound(): void {
    $this->container->get('current_user')->setAccount(User::load(1));

    $form = $this->createFormController();
    $formState = new FormState();
    $this->expectException(NotFoundHttpException::class);
    $form->buildForm([], $formState, 'node', '00000000-0000-0000-0000-000000000000');
  }

  private function createFormController(): SendEntityForm {
    /** @var ClassResolverInterface $resolver */
    $resolver = $this->container->get('class_resolver');
    /** @var SendEntityForm $form */
    $form = $resolver->getInstanceFromDefinition(SendEntityForm::class);
    return $form;
  }

}
