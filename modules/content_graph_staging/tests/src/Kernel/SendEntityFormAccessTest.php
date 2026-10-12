<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_staging\Kernel;

use Drupal\content_graph_staging\Form\SendEntityForm;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests that the send form shows nothing about an entity the sender cannot see.
 *
 * The route takes any entity type and UUID and requires only the send
 * permission, and the form printed the entity's label before anything
 * checked access. The dispatcher refused the submission, but a GET had
 * already confirmed the entity existed and disclosed its title.
 */
#[Group('content_graph_staging')]
#[RunTestsInSeparateProcesses]
final class SendEntityFormAccessTest extends KernelTestBase {

  use UserCreationTrait;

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
    'trash',
    'views',
    'views_bulk_operations',
    'content_graph',
    'content_graph_staging',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['key', 'content_graph_staging', 'filter', 'node', 'system', 'trash', 'user']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // User 1 is a superuser and would pass every check for the wrong reason.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['send content graph to staging', 'access content']));
  }

  /**
   * An unviewable entity is answered exactly like one that does not exist.
   */
  public function testUnviewableEntityIsNotFound(): void {
    $hidden = Node::create(['type' => 'page', 'title' => 'Embargoed merger announcement', 'status' => 0]);
    $hidden->save();

    $this->expectException(NotFoundHttpException::class);
    $this->buildFor((string) $hidden->uuid());
  }

  /**
   * A viewable entity still gets the form, with its label.
   */
  public function testViewableEntityGetsTheForm(): void {
    $visible = Node::create(['type' => 'page', 'title' => 'Published page', 'status' => 1]);
    $visible->save();

    $form = $this->buildFor((string) $visible->uuid());

    $this->assertStringContainsString('Published page', (string) $form['summary']['#markup']);
  }

  /**
   * Builds the send form for a node UUID as the current user.
   */
  private function buildFor(string $uuid): array {
    return $this->container->get('form_builder')->getForm(SendEntityForm::class, 'node', $uuid);
  }

}
