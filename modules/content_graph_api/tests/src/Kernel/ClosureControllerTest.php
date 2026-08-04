<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_api\Kernel;

use Drupal\content_graph_api\Controller\ClosureController;
use Drupal\content_graph_api_test\Hook\TestFieldAccessHooks;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Tests the closure endpoint's response contract.
 *
 * Two things live here rather than in the wrapper's own test.
 *
 * The ETag identifies a body, and two callers with different field access
 * receive different bodies from the same set of entities. Built from
 * content hashes alone it would be identical for both, so any shared cache
 * keyed on it could serve one caller's fields to another. That is the
 * defect this pins.
 *
 * And the caller controls the cost of the query. Roots, depth and result
 * size are all attacker-chosen without bounds, so an authenticated caller
 * could ask for a traversal large enough to exhaust the worker. Each bound
 * refuses rather than truncates, because a truncated closure carries edges
 * pointing at entities missing from the payload.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class ClosureControllerTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_graph',
    'content_graph_api',
    'content_graph_api_test',
    'field',
    'filter',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * A node carrying an open and a restricted field.
   */
  private Node $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system', 'content_graph_api']);
    $this->installSchema('content_graph', [
      'content_graph_entity',
      'content_graph_revision',
      'content_graph_edge',
      'content_graph_asset',
      'content_graph_snapshot',
    ]);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createField('field_open', 'string');
    $this->createField(TestFieldAccessHooks::SECRET_FIELD, 'string');

    $this->createUser();
    $this->node = Node::create([
      'type' => 'article',
      'title' => 'etag host',
      'status' => 1,
      'field_open' => 'public value',
      TestFieldAccessHooks::SECRET_FIELD => 'classified value',
    ]);
    // Saving indexes it inline, which is what puts it in the projection
    // for the traversal to find.
    $this->node->save();
  }

  /**
   * Two callers with different field access get different ETags.
   *
   * The defect: content hashes identify the entities, which are the same
   * for both, so without folding in who is asking these would collide and
   * a shared cache could cross-serve.
   */
  public function testEtagDiffersForCallersWithDifferentFieldAccess(): void {
    $restricted = $this->request(
      $this->createUser(['access content', 'access content graph api']),
      includeFields: TRUE,
    );
    $permitted = $this->request(
      $this->createUser([
        'access content',
        'access content graph api',
        TestFieldAccessHooks::PERMISSION,
      ]),
      includeFields: TRUE,
    );

    $this->assertNotSame(
      $restricted->headers->get('ETag'),
      $permitted->headers->get('ETag'),
      'Callers seeing different fields must not share an ETag.',
    );
    $this->assertStringContainsString('classified value', (string) $permitted->getContent());
    $this->assertStringNotContainsString('classified value', (string) $restricted->getContent());
  }

  /**
   * The same caller gets a stable ETag, so revalidation still works.
   *
   * Guards against the fix degenerating into a per-request value, which
   * would make the ETag useless rather than merely safe.
   */
  public function testEtagIsStableForTheSameCaller(): void {
    $account = $this->createUser(['access content', 'access content graph api']);

    $this->assertSame(
      $this->request($account)->headers->get('ETag'),
      $this->request($account)->headers->get('ETag'),
    );
  }

  /**
   * A matching If-None-Match yields 304 with no body.
   */
  public function testMatchingEtagYields304(): void {
    $account = $this->createUser(['access content', 'access content graph api']);
    $etag = $this->request($account)->headers->get('ETag');

    $response = $this->request($account, ifNoneMatch: (string) $etag);

    $this->assertSame(304, $response->getStatusCode());
    $this->assertSame('', (string) $response->getContent());
  }

  /**
   * The response carries cacheability, without which nothing may cache it.
   */
  public function testResponseIsCacheableAndCarriesContexts(): void {
    $response = $this->request($this->createUser(['access content', 'access content graph api']));

    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertContains(
      'user.permissions',
      $response->getCacheableMetadata()->getCacheContexts(),
      'A response filtered per permission must say so.',
    );
    $this->assertContains('node:' . $this->node->id(), $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Field values arrive only when asked for.
   */
  public function testIncludeFieldsIsOptIn(): void {
    $account = $this->createUser(['access content', 'access content graph api']);

    $without = json_decode((string) $this->request($account)->getContent(), TRUE);
    $with = json_decode((string) $this->request($account, includeFields: TRUE)->getContent(), TRUE);

    $this->assertArrayNotHasKey('fields', $without['entities'][0]);
    $this->assertSame('public value', $with['entities'][0]['fields']['field_open']['values'][0]['value']);
  }

  /**
   * Only the named fields come back.
   *
   * The over-fetching case is the one worth guarding: a caller asking for
   * one field must not receive every field on the entity.
   */
  public function testOnlyRequestedFieldsAreReturned(): void {
    $this->setCurrentUser($this->createUser([
      'access content',
      'access content graph api',
      TestFieldAccessHooks::PERMISSION,
    ]));
    $response = $this->controller()->closure($this->buildRequest([
      'roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]],
      'fields' => ['field_open'],
    ]));
    $fields = json_decode((string) $response->getContent(), TRUE)['entities'][0]['fields'];

    $this->assertSame(['field_open'], array_keys($fields));
    $this->assertSame('public value', $fields['field_open']['values'][0]['value']);
    $this->assertStringNotContainsString('classified value', (string) $response->getContent());
  }

  /**
   * Naming a field the caller may not read still withholds it.
   *
   * Selection narrows the payload; it does not become a way to ask for
   * something access would otherwise refuse.
   */
  public function testSelectingRestrictedFieldStillWithholdsIt(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content graph api']));
    $response = $this->controller()->closure($this->buildRequest([
      'roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]],
      'fields' => [TestFieldAccessHooks::SECRET_FIELD],
    ]));
    $row = json_decode((string) $response->getContent(), TRUE)['entities'][0];

    $this->assertSame([], $row['fields']);
    $this->assertSame(1, $row['redacted_field_count']);
    $this->assertStringNotContainsString('classified value', (string) $response->getContent());
  }

  /**
   * An unknown field name is absent rather than an error.
   *
   * Erroring would let a caller probe which fields a bundle has.
   */
  public function testUnknownFieldNameIsSilentlyAbsent(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content graph api']));
    $response = $this->controller()->closure($this->buildRequest([
      'roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]],
      'fields' => ['field_does_not_exist'],
    ]));

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], json_decode((string) $response->getContent(), TRUE)['entities'][0]['fields']);
  }

  /**
   * Depth beyond the cap is refused.
   */
  public function testExcessiveDepthIsRefused(): void {
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('Depth must be between 0 and 20.');
    $this->request($this->createUser(['access content', 'access content graph api']), depth: 5000);
  }

  /**
   * A non-integer depth is rejected, not silently ignored.
   *
   * Ignoring it handed the caller the maximum depth when they had asked
   * for the shallowest, invisibly.
   */
  public function testNonIntegerDepthIsRejected(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content graph api']));
    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('"depth" must be an integer.');
    $this->controller()->closure($this->buildRequest([
      'roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]],
      'depth' => '3',
    ]));
  }

  /**
   * More roots than the cap is refused.
   *
   * Breadth is the multiplier depth does not bound, so this is the limit
   * that stops one request seeding a traversal from everywhere at once.
   */
  public function testTooManyRootsIsRefused(): void {
    $roots = array_fill(0, 101, ['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]);

    $this->expectException(BadRequestHttpException::class);
    $this->expectExceptionMessage('Too many roots');
    $this->controller()->closure($this->buildRequest(['roots' => $roots]));
  }

  /**
   * A closure larger than the cap is refused rather than truncated.
   *
   * Truncation would return edges pointing at entities absent from the
   * payload, which a consumer cannot distinguish from a broken graph.
   *
   * The projection is seeded directly rather than by saving 500 nodes.
   * That keeps the test quick, and more usefully it proves the cap fires
   * on the traversal result before anything is loaded: none of these
   * entities exist, and the refusal happens anyway.
   */
  public function testOversizedClosureIsRefusedNotTruncated(): void {
    $this->seedOversizedClosure(501);

    $this->setCurrentUser($this->createUser(['access content', 'access content graph api']));
    $this->expectException(UnprocessableEntityHttpException::class);
    $this->expectExceptionMessage('above the limit of 100');
    $this->controller()->closure($this->buildRequest([
      'roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]],
      'include_fields' => TRUE,
    ]));
  }

  /**
   * Raising the configured limit admits a closure the default refuses.
   *
   * The limits are configuration rather than constants precisely so a site
   * with heavier content can lift them without patching code. Asserting
   * refused-then-admitted on the same closure is what proves the config is
   * consulted rather than shadowed by the in-code fallback.
   *
   * The response's own entity count is not the assertion: the seeded rows
   * are not real entities, so access filtering drops them all afterwards.
   * That is correct behaviour and beside the point being tested.
   */
  public function testRaisingConfiguredLimitAdmitsLargerClosure(): void {
    $this->seedOversizedClosure(150);
    $this->setCurrentUser($this->createUser(['access content', 'access content graph api']));
    $body = ['roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]]];

    try {
      $this->controller()->closure($this->buildRequest($body));
      $this->fail('The default limit of 100 should have refused a 151-entity closure.');
    }
    catch (UnprocessableEntityHttpException $e) {
      $this->assertStringContainsString('above the limit of 100', $e->getMessage());
    }

    $this->config('content_graph_api.settings')->set('max_entities', 1000)->save();
    $this->assertSame(200, $this->controller()->closure($this->buildRequest($body))->getStatusCode());
  }

  /**
   * Helper: gives the host node $count neighbours in the projection.
   *
   * Writes rows and edges straight to the projection tables. The targets
   * are deliberately not real entities: the size check runs on the
   * traversal result, so it must refuse before any of them is loaded.
   */
  private function seedOversizedClosure(int $count): void {
    $db = $this->container->get('database');
    $now = 1785440563;
    for ($i = 0; $i < $count; $i++) {
      $uuid = sprintf('ffffffff-0000-4000-8000-%012d', $i);
      $db->insert('content_graph_entity')->fields([
        'entity_type' => 'node',
        'bundle' => 'article',
        'uuid' => $uuid,
        'drupal_id' => (string) (10000 + $i),
        'langcode' => 'en',
        'status' => 1,
        'label' => 'seeded ' . $i,
        'content_hash' => hash('sha256', (string) $i),
        'deleted' => 0,
        'created_at' => $now,
        'updated_at' => $now,
      ])->execute();
      $db->insert('content_graph_edge')->fields([
        'source_entity_type' => 'node',
        'source_uuid' => (string) $this->node->uuid(),
        // Both must match the source's resolved revision and language:
        // outgoingEdges() constrains on them, so an edge left NULL here
        // is simply never walked.
        'source_revision_id' => (string) $this->node->getRevisionId(),
        'source_langcode' => $this->node->language()->getId(),
        'field_name' => 'field_seeded',
        'field_type' => 'entity_reference',
        'delta' => $i,
        'target_entity_type' => 'node',
        'target_uuid' => $uuid,
        'edge_kind' => 'entity_reference',
        'required' => 0,
        'created_at' => $now,
      ])->execute();
    }
  }

  /**
   * Helper: issues a closure request as the given account.
   */
  private function request($account, bool $includeFields = FALSE, int $depth = 3, string $ifNoneMatch = ''): mixed {
    $this->setCurrentUser($account);
    $body = [
      'roots' => [['entity_type' => 'node', 'uuid' => (string) $this->node->uuid()]],
      'depth' => $depth,
    ];
    if ($includeFields) {
      $body['include_fields'] = TRUE;
    }
    return $this->controller()->closure($this->buildRequest($body, $ifNoneMatch));
  }

  /**
   * Helper: builds the controller against the current container.
   *
   * Rebuilt per call because it captures current_user at construction.
   */
  private function controller(): ClosureController {
    return ClosureController::create($this->container);
  }

  /**
   * Helper: builds a POST request carrying the given JSON body.
   */
  private function buildRequest(array $body, string $ifNoneMatch = ''): Request {
    $request = Request::create('/api/content-graph/closure', 'POST', [], [], [], [], json_encode($body));
    if ($ifNoneMatch !== '') {
      $request->headers->set('If-None-Match', $ifNoneMatch);
    }
    return $request;
  }

  /**
   * Helper: adds a field to the article bundle.
   */
  private function createField(string $name, string $type): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => $name,
    ])->save();
  }

}
