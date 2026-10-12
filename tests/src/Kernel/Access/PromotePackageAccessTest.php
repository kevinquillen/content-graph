<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\content_graph\Form\ContentGraphPromoteForm;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Tests that the promote form will not package what its operator cannot see.
 *
 * The form handed any typed-in roots straight to the builder, which
 * serializes the whole closure. Both buttons are covered: Build streams
 * the package, and Preview reports its manifest and counts.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PromotePackageAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * A published root referencing an unpublished node.
   */
  private Node $rootNode;

  /**
   * The unpublished node the root references.
   */
  private Node $hiddenNode;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['field', 'filter', 'node', 'system']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'page'])->save();

    $this->createUser();
    $author = $this->createUser();
    $hidden = Node::create(['type' => 'page', 'title' => 'Unpublished', 'status' => 0, 'uid' => $author->id()]);
    $hidden->save();
    $this->hiddenNode = $hidden;
    $this->rootNode = Node::create([
      'type' => 'page',
      'title' => 'Published root',
      'status' => 1,
      'uid' => $author->id(),
      'field_related' => ['target_id' => $hidden->id()],
    ]);
    $this->rootNode->save();
    $indexer = $this->container->get('content_graph.indexer');
    foreach ([$author, $hidden, $this->rootNode] as $entity) {
      $indexer->indexEntity($entity);
    }
  }

  /**
   * Build is refused, with the reason, and nothing is streamed.
   */
  public function testBuildIsRefused(): void {
    $state = $this->submit($this->exporter(), 'Build & download package');

    $this->assertNull($state->getResponse(), 'No package may be streamed.');
    $this->assertRefusalReported();
  }

  /**
   * Preview is refused too, since it reports what the package would carry.
   */
  public function testPreviewIsRefused(): void {
    $state = $this->submit($this->exporter(), 'Preview plan');

    $this->assertNull($state->get('preview'));
    $this->assertRefusalReported();
  }

  /**
   * An operator who can see the whole closure still gets the package.
   */
  public function testBuildProceedsWhenEverythingIsVisible(): void {
    $state = $this->submit($this->exporter(['bypass node access', 'access user profiles']), 'Build & download package');

    $this->assertInstanceOf(BinaryFileResponse::class, $state->getResponse());
  }

  /**
   * A typed-in selector for hidden content is listed like a missing one.
   *
   * Selectors can be edited directly, so without this anyone who could
   * export could read the title of any entity whose UUID they knew.
   */
  public function testSelectionListDoesNotLabelHiddenContent(): void {
    $this->setCurrentUser($this->exporter());
    $state = (new FormState())->setUserInput([
      'roots' => 'node:' . $this->hiddenNode->uuid() . "\nnode:00000000-0000-4000-8000-000000000000",
    ]);
    $form = $this->container->get('form_builder')->buildForm(ContentGraphPromoteForm::class, $state);
    $html = (string) $this->container->get('renderer')->renderInIsolation($form['roots_wrapper']['selected']);

    $this->assertStringNotContainsString('Unpublished', $html);
    $this->assertSame(2, substr_count($html, 'not found on this site'), 'Hidden and missing look the same.');

    $this->setCurrentUser($this->exporter(['bypass node access']));
    $state = (new FormState())->setUserInput(['roots' => 'node:' . $this->hiddenNode->uuid()]);
    $form = $this->container->get('form_builder')->buildForm(ContentGraphPromoteForm::class, $state);
    $this->assertStringContainsString('Unpublished', (string) $this->container->get('renderer')->renderInIsolation($form['roots_wrapper']['selected']));
  }

  /**
   * Creates an operator who may export, plus any extra permissions.
   */
  private function exporter(array $extra = []): AccountInterface {
    return $this->createUser(array_merge(['access content', 'export content graph packages'], $extra));
  }

  /**
   * Submits the promote form for the root by pressing the named button.
   */
  private function submit(AccountInterface $account, string $button): FormState {
    $this->setCurrentUser($account);
    $state = (new FormState())->setValues([
      'roots' => 'node:' . $this->rootNode->uuid(),
      'include_private' => FALSE,
      'op' => $button,
    ]);
    $this->container->get('form_builder')->submitForm(ContentGraphPromoteForm::class, $state);

    return $state;
  }

  /**
   * Asserts the refusal reached the operator as an error naming the root.
   */
  private function assertRefusalReported(): void {
    $errors = array_map('strval', $this->container->get('messenger')->messagesByType('error'));

    $this->assertCount(1, $errors);
    $this->assertStringContainsString('"Published root"', $errors[0]);
    $this->assertStringNotContainsString('Unpublished', $errors[0]);
  }

}
