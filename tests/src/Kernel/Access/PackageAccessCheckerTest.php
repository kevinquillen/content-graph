<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\Access\PackageAccessChecker;
use Drupal\content_graph\Access\PackageAccessDeniedException;
use Drupal\content_graph_access_test\Hook\RestrictedFieldAccessHooks;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a package is refused when it carries what its sender cannot see.
 *
 * The dispatcher checked view access on the roots and nothing else, and
 * the builder serializes the whole closure and every stored field, so a
 * sender could push a referenced unpublished node, or a field hidden from
 * them, to a destination. Each test pairs a refusal with the same package
 * going through for someone entitled to it, so a checker that refused
 * everything would fail as surely as one that refused nothing.
 *
 * The refusal must also not disclose what it protects: it names the
 * visible entity and field a problem comes from, never the hidden target.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PackageAccessCheckerTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block_content',
    'content_graph',
    'content_graph_access_test',
    'entity_test',
    'field',
    'filter',
    'language',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The author of every node, whom the editor may not view.
   */
  private AccountInterface $author;

  /**
   * May view published content, and nothing restricted.
   */
  private AccountInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('entity_test');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installConfig(['field', 'filter', 'language', 'node', 'system']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();

    $this->createField('node', 'field_open', 'string');
    $this->createField('node', RestrictedFieldAccessHooks::RESTRICTED_FIELD, 'string');
    $this->createField('node', 'field_related', 'entity_reference', 'node');
    $this->createField('node', 'field_block', 'entity_reference', 'block_content');
    $this->createField('node', 'field_custom', 'entity_reference', 'entity_test');

    // User 1 is created first so it never accidentally satisfies a test.
    $this->createUser();
    $this->author = $this->createUser();
    // Deliberately without `access user profiles`: every node references
    // an author the editor cannot view, which must not block a send.
    $this->editor = $this->createUser(['access content']);
  }

  /**
   * A closure the editor can see in full is allowed.
   *
   * Includes the author, an inline block and an empty restricted field,
   * each of which would wrongly refuse a naive check.
   */
  public function testFullyVisibleClosureIsAllowed(): void {
    $block = BlockContent::create(['type' => 'basic', 'info' => 'Inline', 'reusable' => FALSE]);
    $block->save();
    $child = $this->createNode('Public child');
    $root = $this->createNode('Root', [
      'field_open' => 'public value',
      'field_related' => ['target_id' => $child->id()],
      'field_block' => ['target_id' => $block->id()],
    ]);
    $this->index($this->author, $block, $child, $root);

    $this->assertSame([], $this->checker()->problems($this->roots($root), $this->editor));
  }

  /**
   * A referenced entity the sender cannot view refuses the package.
   *
   * The problem is placed on the visible referrer and its field, and the
   * hidden entity's title and UUID appear nowhere.
   */
  public function testHiddenDependencyRefusesThePackage(): void {
    $hidden = $this->createNode('Embargoed merger announcement', ['status' => 0]);
    $root = $this->createNode('Root', ['field_related' => ['target_id' => $hidden->id()]]);
    $this->index($this->author, $hidden, $root);

    $problems = $this->checker()->problems($this->roots($root), $this->editor);

    $this->assertSame(
      [sprintf('Content "Root" (%s) cannot be sent: its field_related field references content you cannot view.', $root->uuid())],
      $problems,
    );
    $this->assertStringNotContainsString('Embargoed', implode(' ', $problems));
    $this->assertStringNotContainsString((string) $hidden->uuid(), implode(' ', $problems));

    $viewsEverything = $this->createUser(['access content', 'bypass node access']);
    $this->assertSame([], $this->checker()->problems($this->roots($root), $viewsEverything));
  }

  /**
   * Hidden content behind hidden content is reported once, at the boundary.
   */
  public function testHiddenChainIsReportedWhereItLeavesVisibleContent(): void {
    $deeper = $this->createNode('Deeper', ['status' => 0]);
    $hidden = $this->createNode('Hidden', ['status' => 0, 'field_related' => ['target_id' => $deeper->id()]]);
    $root = $this->createNode('Root', ['field_related' => ['target_id' => $hidden->id()]]);
    $this->index($this->author, $deeper, $hidden, $root);

    $problems = $this->checker()->problems($this->roots($root), $this->editor);

    $this->assertCount(1, $problems);
    $this->assertStringContainsString('"Root"', $problems[0]);
  }

  /**
   * A stored field the sender cannot read refuses the package.
   *
   * Applies to dependencies as well as roots, since both are serialized.
   */
  public function testUnreadableFieldRefusesThePackage(): void {
    $child = $this->createNode('Child', [RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'classified']);
    $root = $this->createNode('Root', [
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'classified',
      'field_related' => ['target_id' => $child->id()],
    ]);
    $this->index($this->author, $child, $root);

    $problems = $this->checker()->problems($this->roots($root), $this->editor);

    $this->assertEqualsCanonicalizing([
      sprintf('Content "Root" (%s) cannot be sent: you cannot view its field_restricted field.', $root->uuid()),
      sprintf('Content "Child" (%s) cannot be sent: you cannot view its field_restricted field.', $child->uuid()),
    ], $problems);
    $this->assertStringNotContainsString('classified', implode(' ', $problems));

    $allowed = $this->createUser(['access content', RestrictedFieldAccessHooks::PERMISSION]);
    $this->assertSame([], $this->checker()->problems($this->roots($root), $allowed));
  }

  /**
   * A translation the sender cannot view refuses the package.
   *
   * Every translation travels in the package, and an unpublished one is
   * hidden even when the default translation is published.
   */
  public function testHiddenTranslationRefusesThePackage(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $root = $this->createNode('Root');
    $root->addTranslation('de', ['title' => 'Wurzel', 'status' => 0])->save();
    $this->index($this->author, $root);

    $this->assertNotSame([], $this->checker()->problems($this->roots($root), $this->editor));

    // Access decisions are memoized per request, and this is still one.
    $root->getTranslation('de')->setPublished()->save();
    $this->container->get('content_graph.access_wrapper')->reset();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertSame([], $this->checker()->problems($this->roots($root), $this->editor));
  }

  /**
   * A custom entity type is judged by its own access handler.
   */
  public function testCustomEntityTypeUsesItsOwnAccess(): void {
    $custom = EntityTest::create(['name' => 'Custom', 'user_id' => $this->author->id()]);
    $custom->save();
    $root = $this->createNode('Root', ['field_custom' => ['target_id' => $custom->id()]]);
    $this->index($this->author, $custom, $root);

    $this->assertNotSame([], $this->checker()->problems($this->roots($root), $this->editor));
    $viewsTestEntities = $this->createUser(['access content', 'view test entity']);
    $this->assertSame([], $this->checker()->problems($this->roots($root), $viewsTestEntities));
  }

  /**
   * The bypass permission skips the check, as it does for the previews.
   */
  public function testBypassIsAllowedEverything(): void {
    $hidden = $this->createNode('Hidden', ['status' => 0]);
    $root = $this->createNode('Root', [
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'classified',
      'field_related' => ['target_id' => $hidden->id()],
    ]);
    $this->index($this->author, $hidden, $root);

    $this->assertSame([], $this->checker()->problems($this->roots($root), $this->createUser(['view all content graph entities'])));
  }

  /**
   * The asserting form throws with every problem attached.
   */
  public function testAssertThrowsWithTheProblems(): void {
    $hidden = $this->createNode('Hidden', ['status' => 0]);
    $root = $this->createNode('Root', [
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'classified',
      'field_related' => ['target_id' => $hidden->id()],
    ]);
    $this->index($this->author, $hidden, $root);

    try {
      $this->checker()->assertCanPackage($this->roots($root), $this->editor);
      $this->fail('The package was allowed.');
    }
    catch (PackageAccessDeniedException $e) {
      $this->assertCount(2, $e->problems);
      $this->assertInstanceOf(\InvalidArgumentException::class, $e, 'Dispatch callers already report this type to the operator.');
    }
  }

  /**
   * Returns the checker under test.
   */
  private function checker(): PackageAccessChecker {
    return $this->container->get(PackageAccessChecker::class);
  }

  /**
   * Builds the root list for one entity.
   */
  private function roots(EntityInterface $entity): array {
    return [['entity_type' => $entity->getEntityTypeId(), 'uuid' => (string) $entity->uuid()]];
  }

  /**
   * Indexes entities into the projection, dependencies first.
   */
  private function index(EntityInterface ...$entities): void {
    $indexer = $this->container->get('content_graph.indexer');
    foreach ($entities as $entity) {
      $indexer->indexEntity($entity);
    }
  }

  /**
   * Creates and saves a published article owned by the author.
   */
  private function createNode(string $title, array $values = []): Node {
    $node = Node::create($values + ['type' => 'article', 'title' => $title, 'status' => 1, 'uid' => $this->author->id()]);
    $node->save();

    return $node;
  }

  /**
   * Adds a field to the article bundle.
   */
  private function createField(string $entityType, string $name, string $type, ?string $targetType = NULL): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'type' => $type,
      'settings' => $targetType !== NULL ? ['target_type' => $targetType] : [],
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'bundle' => 'article',
      'translatable' => TRUE,
    ])->save();
  }

}
