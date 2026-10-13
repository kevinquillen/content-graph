<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph_access_test\Hook\RestrictedFieldAccessHooks;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a filtered closure holds only what the viewer may see.
 *
 * GraphAccessWrapper::filterClosure() is what the Content Graph API and
 * the package access check build on. The fixture is built so each way of
 * leaking is distinguishable:
 *
 * - an unpublished child the editor cannot view, which itself references
 *   a published grandchild, so a leak through a hidden intermediate shows
 *   up as a stray row;
 * - a reference field the editor may not read pointing at an otherwise
 *   public node, so a leak through a hidden field shows up as an edge;
 * - two inline blocks, one embedded in the visible root and one in the
 *   hidden child, which have no access of their own and must take their
 *   parent's.
 *
 * Each case is asserted from both sides: the editor must not see it, and
 * a viewer entitled to it must, so a filter that hid everything would fail.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphAccessWrapperClosureTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block_content',
    'content_graph',
    'entity_test',
    'content_graph_access_test',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * The published root every closure starts from.
   */
  private Node $rootNode;

  /**
   * A published child the editor can see.
   */
  private Node $publicChild;

  /**
   * An unpublished child owned by someone else.
   */
  private Node $hiddenChild;

  /**
   * A published node reachable only through the hidden child.
   */
  private Node $grandchild;

  /**
   * A published node reachable only through the restricted reference.
   */
  private Node $restrictedTarget;

  /**
   * A non-reusable block embedded in the root.
   */
  private BlockContent $rootBlock;

  /**
   * A non-reusable block embedded in the hidden child.
   */
  private BlockContent $hiddenBlock;

  /**
   * The author of every node, viewable by the editor.
   */
  private AccountInterface $author;

  /**
   * Holds `view content graph` and `access content` only.
   */
  private AccountInterface $editor;

  /**
   * The editor plus the permission that lifts the field restriction.
   */
  private AccountInterface $privileged;

  /**
   * Holds the bypass, and deliberately not `access content`.
   */
  private AccountInterface $bypass;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('entity_test');
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
    ]);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();

    $this->createField(RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD, 'entity_reference', 'node');
    $this->createField('field_related', 'entity_reference', 'node', -1);
    $this->createField('field_block', 'entity_reference', 'block_content');

    // User 1 is created first so it never accidentally satisfies a test.
    $this->createUser();
    // Authors are graphed through `uid`, so the editor is allowed to view
    // user profiles; otherwise every closure would also redact its author
    // and the counts below would be about users rather than content.
    $this->author = $this->createUser();
    $this->editor = $this->createUser(['access content', 'access user profiles', 'view content graph']);
    $this->privileged = $this->createUser([
      'access content',
      'access user profiles',
      'view content graph',
      RestrictedFieldAccessHooks::PERMISSION,
    ]);
    $this->bypass = $this->createUser(['view content graph', 'view all content graph entities']);

    $this->grandchild = $this->createNode('Grandchild');
    $this->hiddenBlock = $this->createInlineBlock('Hidden block');
    $this->hiddenChild = $this->createNode('Hidden child', [
      'status' => 0,
      'field_related' => ['target_id' => $this->grandchild->id()],
      'field_block' => ['target_id' => $this->hiddenBlock->id()],
    ]);
    $this->publicChild = $this->createNode('Public child');
    $this->restrictedTarget = $this->createNode('Restricted target');
    $this->rootBlock = $this->createInlineBlock('Root block');
    $this->rootNode = $this->createNode('Root', [
      RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD => ['target_id' => $this->restrictedTarget->id()],
      'field_related' => [['target_id' => $this->publicChild->id()], ['target_id' => $this->hiddenChild->id()]],
      'field_block' => ['target_id' => $this->rootBlock->id()],
    ]);

    $indexer = $this->container->get('content_graph.indexer');
    $graphed = [
      $this->author,
      $this->grandchild,
      $this->hiddenBlock,
      $this->hiddenChild,
      $this->publicChild,
      $this->restrictedTarget,
      $this->rootBlock,
      $this->rootNode,
    ];
    foreach ($graphed as $entity) {
      $indexer->indexEntity($entity);
    }
  }

  /**
   * The editor's closure stops at everything they may not see.
   *
   * The grandchild is published, so it is dropped only because the sole
   * path to it runs through the hidden child.
   */
  public function testClosureOmitsWhatTheEditorCannotSee(): void {
    $closure = $this->filteredClosure($this->editor, $this->rootNode);
    $keys = $this->entityKeys($closure);

    $this->assertEqualsCanonicalizing(
      $this->visibleToEditor(),
      $keys,
      'Only the root, its public child, its inline block and its author are visible.',
    );
    $this->assertNotContains(RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD, $this->edgeFields($closure));
    $this->assertStringNotContainsString((string) $this->hiddenChild->uuid(), json_encode($closure, JSON_THROW_ON_ERROR));
    $this->assertSame(4, $closure['redacted_count'], 'The hidden child, its block, the grandchild and the restricted target are counted.');
  }

  /**
   * The bypass sees the whole closure, so the filter is not just hiding.
   */
  public function testBypassSeesTheWholeClosure(): void {
    $closure = $this->filteredClosure($this->bypass, $this->rootNode);
    $keys = $this->entityKeys($closure);

    $everything = [
      $this->rootNode,
      $this->publicChild,
      $this->hiddenChild,
      $this->grandchild,
      $this->restrictedTarget,
      $this->rootBlock,
      $this->hiddenBlock,
    ];
    foreach ($everything as $entity) {
      $this->assertContains($this->key($entity), $keys);
    }
    $this->assertContains(RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD, $this->edgeFields($closure));
    $this->assertSame(0, $closure['redacted_count']);
  }

  /**
   * A missing dependency reached through a hidden entity is withheld.
   *
   * Its `path` names every entity the walk went through, so showing it
   * would disclose the hidden one's UUID. Built by hand, since a real
   * dangling reference is cleaned up as soon as the closure is re-indexed.
   */
  public function testMissingDependencyThroughHiddenEntityIsWithheld(): void {
    $throughRoot = $this->missingEntry([$this->rootNode], 'f0000000-0000-4000-8000-000000000001');
    $throughHidden = $this->missingEntry([$this->rootNode, $this->hiddenChild], 'f0000000-0000-4000-8000-000000000002');
    $closure = [
      'entities' => [$this->row($this->rootNode), $this->row($this->hiddenChild)],
      'edges' => [],
      'missing' => [$throughRoot, $throughHidden],
      'cycles' => [],
    ];
    $wrapper = $this->container->get('content_graph.access_wrapper');

    $this->assertSame([$throughRoot], $wrapper->filterClosure($closure, $this->editor)['missing']);
    $this->assertSame([$throughRoot, $throughHidden], $wrapper->filterClosure($closure, $this->bypass)['missing']);
  }

  /**
   * Field access alone decides the restricted reference, not a hardcoded rule.
   */
  public function testRestrictedReferenceAppearsForViewerAllowedTheField(): void {
    $closure = $this->filteredClosure($this->privileged, $this->rootNode);

    $this->assertContains($this->key($this->restrictedTarget), $this->entityKeys($closure));
    $this->assertContains(RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD, $this->edgeFields($closure));
    $this->assertNotContains($this->key($this->hiddenChild), $this->entityKeys($closure));
  }

  /**
   * An inline block takes its access from whatever embeds it.
   *
   * Without that it is forbidden to everyone, because core denies a
   * non-reusable block with no access dependency. With it, the block in
   * the visible root shows and the block in the hidden child does not.
   */
  public function testInlineBlocksInheritTheirParentsAccess(): void {
    $wrapper = $this->container->get('content_graph.access_wrapper');

    $this->assertTrue($wrapper->canViewEntity($this->reload($this->rootBlock), $this->editor));
    $this->assertFalse($wrapper->canViewEntity($this->reload($this->hiddenBlock), $this->editor));
  }

  /**
   * A custom entity type is filtered by its own access handler.
   *
   * Nothing in the filter knows about nodes. entity_test grants view only
   * with `view test entity`, so the same closure comes out differently for
   * two viewers who differ in that permission alone.
   */
  public function testCustomEntityTypeIsFilteredByItsOwnAccessHandler(): void {
    $this->createField('field_custom', 'entity_reference', 'entity_test');
    $custom = EntityTest::create(['name' => 'Custom target', 'user_id' => $this->author->id()]);
    $custom->save();
    $host = $this->createNode('Custom host', ['field_custom' => ['target_id' => $custom->id()]]);
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($custom);
    $indexer->indexEntity($host);

    $canView = $this->createUser(['access content', 'access user profiles', 'view content graph', 'view test entity']);

    $this->assertNotContains($this->key($custom), $this->entityKeys($this->filteredClosure($this->editor, $host)));
    $this->assertContains($this->key($custom), $this->entityKeys($this->filteredClosure($canView, $host)));
  }

  /**
   * Returns the keys of everything in the root's closure the editor may see.
   */
  private function visibleToEditor(): array {
    return [
      $this->key($this->rootNode),
      $this->key($this->publicChild),
      $this->key($this->rootBlock),
      $this->key($this->author),
    ];
  }

  /**
   * Builds a projection-shaped closure row for an entity.
   */
  private function row(EntityInterface $entity): array {
    return ['entity_type' => $entity->getEntityTypeId(), 'uuid' => (string) $entity->uuid(), 'langcode' => 'en'];
  }

  /**
   * Builds a traversal-shaped missing entry reached through the given chain.
   */
  private function missingEntry(array $through, string $targetUuid): array {
    $path = array_map(fn (EntityInterface $entity): string => $this->key($entity) . ':en', $through);
    $path[] = 'node:' . $targetUuid;

    return [
      'target_entity_type' => 'node',
      'target_uuid' => $targetUuid,
      'revision_id' => NULL,
      'langcode' => NULL,
      'path' => $path,
      'reason' => 'missing',
      'required' => TRUE,
    ];
  }

  /**
   * Walks a root's closure and filters it for the account, as the API does.
   */
  private function filteredClosure(AccountInterface $account, EntityInterface $root): array {
    $roots = [['entity_type' => $root->getEntityTypeId(), 'uuid' => (string) $root->uuid()]];
    $closure = $this->container->get('content_graph.traversal')->dependencyClosure($roots);

    return $this->container->get('content_graph.access_wrapper')->filterClosure($closure, $account, roots: $roots);
  }

  /**
   * Returns the "entity_type:uuid" keys of a closure's entities.
   */
  private function entityKeys(array $closure): array {
    return array_map(
      static fn (array $row): string => $row['entity_type'] . ':' . $row['uuid'],
      $closure['entities'],
    );
  }

  /**
   * Returns the field names of a closure's edges.
   */
  private function edgeFields(array $closure): array {
    return array_column($closure['edges'], 'field_name');
  }

  /**
   * Returns the "entity_type:uuid" key of an entity.
   */
  private function key(EntityInterface $entity): string {
    return $entity->getEntityTypeId() . ':' . $entity->uuid();
  }

  /**
   * Loads a fresh copy, so no access dependency carries over from setup.
   */
  private function reload(EntityInterface $entity): EntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId());
    $storage->resetCache([$entity->id()]);

    return $storage->load($entity->id());
  }

  /**
   * Creates and saves a published article.
   */
  private function createNode(string $title, array $values = []): Node {
    $node = Node::create($values + ['type' => 'article', 'title' => $title, 'status' => 1, 'uid' => $this->author->id()]);
    $node->save();

    return $node;
  }

  /**
   * Creates and saves a non-reusable block, the shape of an inline block.
   */
  private function createInlineBlock(string $label): BlockContent {
    $block = BlockContent::create(['type' => 'basic', 'info' => $label, 'reusable' => FALSE]);
    $block->save();

    return $block;
  }

  /**
   * Adds a field to a bundle, the article bundle unless told otherwise.
   */
  private function createField(string $name, string $type, ?string $targetType = NULL, int $cardinality = 1, string $entityType = 'node', string $bundle = 'article'): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'type' => $type,
      'cardinality' => $cardinality,
      'settings' => $targetType !== NULL ? ['target_type' => $targetType] : [],
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'bundle' => $bundle,
    ])->save();
  }

}
