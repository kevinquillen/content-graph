<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph\Kernel\Access;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_graph\Controller\ContentGraphEntityPreviewController;
use Drupal\content_graph\Form\ContentGraphPreviewForm;
use Drupal\content_graph_access_test\Hook\RestrictedFieldAccessHooks;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\Core\Entity\EntityInterface;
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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests that the graph previews show a viewer only what they may see.
 *
 * The preview JSON routes take an entity type and UUID from the path and
 * were gated by `view content graph` alone, so any holder could read any
 * entity's fields and its whole dependency closure, unpublished content
 * included. The fixture is built so each way of leaking is distinguishable:
 *
 * - an unpublished child the editor cannot view, which itself references
 *   a published grandchild, so a leak through a hidden intermediate shows
 *   up as a stray row;
 * - a field the editor may not read, and a reference field the editor may
 *   not read pointing at an otherwise public node, so a leak through a
 *   hidden field shows up as a value or an edge;
 * - two inline blocks, one embedded in the visible root and one in the
 *   hidden child, which have no access of their own and must take their
 *   parent's.
 *
 * Each case is asserted from both sides: the editor must not see it, and
 * a viewer entitled to it must, so a filter that hid everything would fail.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class PreviewAccessTest extends KernelTestBase {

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
   * The published root every preview starts from.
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

    $this->createField('field_open', 'string');
    $this->createField(RestrictedFieldAccessHooks::RESTRICTED_FIELD, 'string');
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
      'field_open' => 'public value',
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'classified value',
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
   */
  public function testClosureOmitsWhatTheEditorCannotSee(): void {
    $closure = $this->rawClosure($this->editor, $this->rootNode);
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
    $closure = $this->rawClosure($this->bypass, $this->rootNode);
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
   * would disclose the hidden one's UUID. Built by hand because the
   * previews re-index the closure before reading it, so a real dangling
   * reference cannot be held in place long enough to reach the filter.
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
    $closure = $this->rawClosure($this->privileged, $this->rootNode);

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
   * with `view test entity`, so the same closure and the same entity panel
   * come out differently for two viewers who differ in that permission
   * alone, and its fields go through the same field access as a node's.
   */
  public function testCustomEntityTypeIsFilteredByItsOwnAccessHandler(): void {
    $this->createField(RestrictedFieldAccessHooks::RESTRICTED_FIELD, 'string', NULL, 1, 'entity_test', 'entity_test');
    $this->createField('field_custom', 'entity_reference', 'entity_test');
    $custom = EntityTest::create([
      'name' => 'Custom target',
      'user_id' => $this->author->id(),
      RestrictedFieldAccessHooks::RESTRICTED_FIELD => 'custom classified',
    ]);
    $custom->save();
    $host = $this->createNode('Custom host', ['field_custom' => ['target_id' => $custom->id()]]);
    $indexer = $this->container->get('content_graph.indexer');
    $indexer->indexEntity($custom);
    $indexer->indexEntity($host);

    $canView = $this->createUser(['access content', 'access user profiles', 'view content graph', 'view test entity']);

    $this->assertNotContains($this->key($custom), $this->entityKeys($this->rawClosure($this->editor, $host)));
    $this->assertContains($this->key($custom), $this->entityKeys($this->rawClosure($canView, $host)));

    $this->setCurrentUser($this->editor);
    try {
      $this->controller()->entityJson('entity_test', (string) $custom->uuid());
      $this->fail('The entity panel served a custom entity the viewer cannot see.');
    }
    catch (NotFoundHttpException) {
      $this->addToAssertionCount(1);
    }

    $payload = $this->entityPanel($canView, $custom);
    $this->assertSame('Custom target', $payload['fields']['name']);
    $this->assertArrayNotHasKey(RestrictedFieldAccessHooks::RESTRICTED_FIELD, $payload['fields']);
    $this->assertStringNotContainsString('custom classified', json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * A root the viewer cannot see is reported as not found, on both routes.
   */
  public function testClosureOfHiddenRootIsNotFound(): void {
    $this->setCurrentUser($this->editor);
    $controller = $this->controller();

    foreach (['entityClosureRawJson', 'entityClosureGraphJson'] as $method) {
      try {
        $controller->{$method}(new Request(), 'node', (string) $this->hiddenChild->uuid());
        $this->fail(sprintf('%s served a root the viewer cannot see.', $method));
      }
      catch (NotFoundHttpException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * The graph view carries the same filtering as the raw closure.
   */
  public function testGraphViewOmitsWhatTheEditorCannotSee(): void {
    $this->setCurrentUser($this->editor);
    $payload = $this->decode($this->controller()->entityClosureGraphJson(new Request(), 'node', (string) $this->rootNode->uuid()));

    $this->assertEqualsCanonicalizing($this->visibleToEditor(), array_column($payload['nodes'], 'id'));
    $this->assertNotContains(RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD, array_column($payload['edges'], 'label'));
  }

  /**
   * Two viewers who see different closures never share a cached copy.
   */
  public function testViewersWithDifferentClosuresGetDifferentEtags(): void {
    $this->setCurrentUser($this->editor);
    $editorEtag = $this->controller()->entityClosureRawJson(new Request(), 'node', (string) $this->rootNode->uuid())->headers->get('ETag');

    $this->setCurrentUser($this->bypass);
    $request = new Request();
    $request->headers->set('If-None-Match', $editorEtag);
    $response = $this->controller()->entityClosureRawJson($request, 'node', (string) $this->rootNode->uuid());

    $this->assertSame(200, $response->getStatusCode(), 'The editor\'s ETag must not revalidate the bypass viewer\'s closure.');
    $this->assertNotSame($editorEtag, $response->headers->get('ETag'));
  }

  /**
   * Viewers who differ only in one edge never share a cached copy.
   *
   * The restricted target is also reached through an ordinary reference
   * here, so it stays in both viewers' entity sets and neither has
   * anything redacted. The only difference is the restricted edge, which
   * is exactly what a summary-based ETag missed.
   */
  public function testEtagCoversEdgesNotJustEntities(): void {
    $this->rootNode->get('field_related')->appendItem(['target_id' => $this->restrictedTarget->id()]);
    $this->rootNode->save();
    $this->container->get('content_graph.indexer')->indexEntity($this->rootNode);

    $withEdge = $this->rawClosure($this->privileged, $this->rootNode);
    $withoutEdge = $this->rawClosure($this->editor, $this->rootNode);
    $this->assertSame($this->entityKeys($withEdge), $this->entityKeys($withoutEdge), 'Precondition: same entities.');
    $this->assertSame($withEdge['redacted_count'], $withoutEdge['redacted_count'], 'Precondition: same redaction.');
    $this->assertNotSame($this->edgeFields($withEdge), $this->edgeFields($withoutEdge), 'Precondition: different edges.');

    $this->setCurrentUser($this->privileged);
    $privilegedEtag = $this->controller()->entityClosureRawJson(new Request(), 'node', (string) $this->rootNode->uuid())->headers->get('ETag');

    $this->setCurrentUser($this->editor);
    $request = new Request();
    $request->headers->set('If-None-Match', $privilegedEtag);
    $response = $this->controller()->entityClosureRawJson($request, 'node', (string) $this->rootNode->uuid());

    $this->assertSame(200, $response->getStatusCode(), 'A copy showing the restricted edge must not revalidate.');
  }

  /**
   * The entity panel withholds restricted fields from every place they live.
   *
   * A value can surface three ways: the readable field map, the normalized
   * payload, and the projection row's stored document, which holds every
   * field unfiltered.
   */
  public function testEntityPanelWithholdsRestrictedFields(): void {
    $payload = $this->entityPanel($this->editor, $this->rootNode);

    $this->assertSame('public value', $payload['fields']['field_open']);
    $this->assertArrayNotHasKey(RestrictedFieldAccessHooks::RESTRICTED_FIELD, $payload['fields']);
    $this->assertArrayHasKey('field_open', $payload['normalized']['fields']);
    $this->assertArrayNotHasKey(RestrictedFieldAccessHooks::RESTRICTED_FIELD, $payload['normalized']['fields']);
    $this->assertArrayNotHasKey('document', $payload['graph_row']);
    $this->assertStringNotContainsString('classified value', json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * The entity panel shows restricted fields to a viewer allowed them.
   */
  public function testEntityPanelShowsRestrictedFieldsWhenAllowed(): void {
    $payload = $this->entityPanel($this->privileged, $this->rootNode);

    $this->assertSame('classified value', $payload['fields'][RestrictedFieldAccessHooks::RESTRICTED_FIELD]);
    $this->assertArrayHasKey(RestrictedFieldAccessHooks::RESTRICTED_FIELD, $payload['normalized']['fields']);
  }

  /**
   * Outgoing edges drop restricted fields and targets the viewer cannot see.
   */
  public function testEntityPanelFiltersOutgoingEdges(): void {
    $editorTargets = array_column($this->entityPanel($this->editor, $this->rootNode)['outgoing_edges'], 'target_uuid');
    $bypassTargets = array_column($this->entityPanel($this->bypass, $this->rootNode)['outgoing_edges'], 'target_uuid');

    $this->assertEqualsCanonicalizing(
      [(string) $this->publicChild->uuid(), (string) $this->rootBlock->uuid(), (string) $this->author->uuid()],
      array_values(array_unique($editorTargets)),
      'The author is reached twice, through uid and revision_uid.',
    );
    $this->assertContains((string) $this->hiddenChild->uuid(), $bypassTargets);
    $this->assertContains((string) $this->restrictedTarget->uuid(), $bypassTargets);
  }

  /**
   * The entity panel reports a hidden entity as not found.
   */
  public function testEntityPanelOfHiddenEntityIsNotFound(): void {
    $this->setCurrentUser($this->editor);

    $this->expectException(NotFoundHttpException::class);
    $this->controller()->entityJson('node', (string) $this->hiddenChild->uuid());
  }

  /**
   * A row that outlived its entity is shown to the bypass and no one else.
   *
   * With the entity gone there is nothing to check access against, and
   * the row still carries the label and hash of content that may have been
   * restricted.
   */
  public function testOrphanedProjectionRowIsVisibleOnlyToTheBypass(): void {
    $uuid = (string) $this->publicChild->uuid();
    $this->publicChild->delete();
    $this->assertNotEmpty($this->container->get('content_graph.database')->rows('content_graph_entity', ['uuid' => $uuid]), 'Deletion is queued, so the row outlives the entity.');

    $this->setCurrentUser($this->bypass);
    $payload = $this->decode($this->controller()->entityJson('node', $uuid));
    $this->assertFalse($payload['exists']);

    $this->setCurrentUser($this->editor);
    $this->expectException(NotFoundHttpException::class);
    $this->controller()->entityJson('node', $uuid);
  }

  /**
   * The preview form treats a hidden root exactly like a missing one.
   */
  public function testPreviewFormRefusesHiddenRoot(): void {
    $hidden = $this->submitPreviewForm($this->editor, (string) $this->hiddenChild->id());
    $missing = $this->submitPreviewForm($this->editor, '999999');

    $this->assertSame(
      array_map('strval', $missing->getErrors()),
      array_map('strval', $hidden->getErrors()),
      'The error for a hidden root must not differ from the error for a missing one.',
    );
    $this->assertNotEmpty($hidden->getErrors());
    $this->assertNull($hidden->get('content_graph_preview'));
  }

  /**
   * The preview form filters its closure like the endpoints do.
   */
  public function testPreviewFormFiltersTheClosure(): void {
    $state = $this->submitPreviewForm($this->editor, (string) $this->rootNode->id());
    $this->assertSame([], $state->getErrors());

    $preview = $state->get('content_graph_preview');
    $this->assertEqualsCanonicalizing($this->visibleToEditor(), $this->entityKeys($preview));
    $this->assertNotContains(RestrictedFieldAccessHooks::RESTRICTED_REFERENCE_FIELD, $this->edgeFields($preview));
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
   * Builds the controller under test from the container.
   */
  private function controller(): ContentGraphEntityPreviewController {
    return ContentGraphEntityPreviewController::create($this->container);
  }

  /**
   * Fetches the raw closure for an entity as the given account.
   */
  private function rawClosure(AccountInterface $account, EntityInterface $root): array {
    $this->setCurrentUser($account);

    return $this->decode($this->controller()->entityClosureRawJson(new Request(), $root->getEntityTypeId(), (string) $root->uuid()));
  }

  /**
   * Fetches the entity panel payload for an entity as the given account.
   */
  private function entityPanel(AccountInterface $account, EntityInterface $entity): array {
    $this->setCurrentUser($account);

    return $this->decode($this->controller()->entityJson($entity->getEntityTypeId(), (string) $entity->uuid()));
  }

  /**
   * Submits the preview form for a node as the given account.
   */
  private function submitPreviewForm(AccountInterface $account, string $identifier): FormState {
    $this->setCurrentUser($account);
    $state = (new FormState())->setValues([
      'entity_type' => 'node',
      'identifier' => $identifier,
      'max_depth' => 50,
      'index_root' => FALSE,
      'op' => 'Preview graph',
    ]);
    $this->container->get('form_builder')->submitForm(ContentGraphPreviewForm::class, $state);

    return $state;
  }

  /**
   * Decodes a JSON response body.
   */
  private function decode(Response $response): array {
    $this->assertSame(200, $response->getStatusCode());

    return json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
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
