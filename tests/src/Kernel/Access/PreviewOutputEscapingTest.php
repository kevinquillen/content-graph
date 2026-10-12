<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\content_graph\Form\ContentGraphPreviewForm;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the preview form prints graph data as text, never markup.
 *
 * The preview's JSON block was an html_tag #value, which core only runs
 * through Xss::filterAdmin(). That strips event handlers and script, so it
 * was not script execution, but every tag on the admin list still
 * rendered: a label of `<b>` came out bold, and `<img src=x>` loaded an
 * image chosen by whoever wrote the label. Graph data is content, so it
 * must come out as the literal text it is.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PreviewOutputEscapingTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * A label carrying tags that filterAdmin() would let through.
   */
  private const HOSTILE_LABEL = '<b>bold</b> <img src=x onerror=alert(1)> <a href="https://example.com">link</a>';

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['filter', 'node', 'system']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content', 'view content graph']));
  }

  /**
   * A hostile label renders as escaped text and as no element at all.
   */
  public function testLabelsRenderAsText(): void {
    $node = Node::create(['type' => 'article', 'title' => self::HOSTILE_LABEL, 'status' => 1]);
    $node->save();
    $this->container->get('content_graph.indexer')->indexEntity($node);

    $formBuilder = $this->container->get('form_builder');
    $submitted = (new FormState())->setValues([
      'entity_type' => 'node',
      'identifier' => (string) $node->id(),
      'max_depth' => 5,
      'index_root' => FALSE,
      'op' => 'Preview graph',
    ]);
    $formBuilder->submitForm(ContentGraphPreviewForm::class, $submitted);
    $this->assertSame([], $submitted->getErrors());

    $state = (new FormState())->set('content_graph_preview', $submitted->get('content_graph_preview'));
    $form = $formBuilder->buildForm(ContentGraphPreviewForm::class, $state);
    $html = (string) $this->container->get('renderer')->renderInIsolation($form['preview']);

    $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html, 'The JSON block shows the label as written.');
    $this->assertStringNotContainsString('<b>', $html);
    $this->assertStringNotContainsString('<img', $html);
    $this->assertStringNotContainsString('href="https://example.com"', $html);
  }

}
