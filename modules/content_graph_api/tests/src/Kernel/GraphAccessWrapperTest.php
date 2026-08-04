<?php

declare(strict_types=1);

namespace Drupal\Tests\content_graph_api\Kernel;

use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\content_graph_api\Access\GraphAccessWrapper;
use Drupal\content_graph_api_test\Hook\TestFieldAccessHooks;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Database;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the API's access boundary once field values travel.
 *
 * The wrapper previously filtered whole entities and nothing else, which
 * was sufficient while the API returned structure only. Serving field
 * values makes two further boundaries load-bearing: a viewable entity can
 * carry fields the caller may not read, and a restricted reference field
 * would otherwise still disclose its targets through the edge list, since
 * references live in the edge table rather than the field payload.
 *
 * It also pins the cacheability contract. Access results are cacheability
 * metadata, so bubbling them yields exactly the contexts the decisions
 * varied on. Getting that wrong is not a slow response, it is one caller's
 * data served to another.
 */
#[Group('content_graph')]
#[RunTestsInSeparateProcesses]
final class GraphAccessWrapperTest extends KernelTestBase {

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
   * The wrapper under test.
   */
  private GraphAccessWrapper $wrapper;

  /**
   * A node carrying both an ordinary and a restricted field.
   */
  private Node $node;

  /**
   * The node the restricted reference field points at.
   */
  private Node $secretTarget;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['field', 'filter', 'node', 'system']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $this->createField('field_open', 'string');
    $this->createField(TestFieldAccessHooks::SECRET_FIELD, 'string');
    $this->createField(TestFieldAccessHooks::OWNER_ONLY_FIELD, 'string');
    $this->createField(TestFieldAccessHooks::SECRET_REFERENCE_FIELD, 'entity_reference');

    // User 1 is created first so it never accidentally satisfies a test.
    $this->createUser();

    $this->secretTarget = Node::create(['type' => 'article', 'title' => 'secret target', 'status' => 1]);
    $this->secretTarget->save();

    $this->node = Node::create([
      'type' => 'article',
      'title' => 'host',
      'status' => 1,
      'field_open' => 'public value',
      TestFieldAccessHooks::SECRET_FIELD => 'classified value',
      TestFieldAccessHooks::OWNER_ONLY_FIELD => 'owner only value',
      TestFieldAccessHooks::SECRET_REFERENCE_FIELD => ['target_id' => $this->secretTarget->id()],
    ]);
    $this->node->save();

    $this->wrapper = $this->container->get('content_graph_api.access_wrapper');
  }

  /**
   * Structure-only remains the default, so no consumer gains fields silently.
   */
  public function testFieldValuesAreOmittedUnlessRequested(): void {
    $result = $this->wrapper->filterClosure($this->closureForHost(), $this->reader());

    $this->assertCount(1, $result['entities']);
    $this->assertArrayNotHasKey('fields', $result['entities'][0]);
  }

  /**
   * Requested field values arrive, minus reference fields.
   *
   * Reference fields are the edges, so repeating them inside the row would
   * duplicate the graph and give a consumer two sources of truth.
   */
  public function testRequestedFieldValuesArriveWithoutReferenceFields(): void {
    $result = $this->wrapper->filterClosure(
      $this->closureForHost(),
      $this->privilegedReader(),
      NULL,
      TRUE,
    );

    $fields = $result['entities'][0]['fields'];
    $this->assertSame('public value', $fields['field_open']['values'][0]['value']);
    $this->assertSame('string', $fields['field_open']['type']);
    $this->assertArrayHasKey(TestFieldAccessHooks::SECRET_FIELD, $fields, 'A permitted caller sees the restricted field.');
    $this->assertArrayNotHasKey(
      TestFieldAccessHooks::SECRET_REFERENCE_FIELD,
      $fields,
      'Reference fields belong to the edge list, not the field payload.',
    );
  }

  /**
   * A field the caller cannot read is withheld and counted.
   *
   * The count matters: without it a consumer cannot distinguish a field
   * that is empty from one it is not allowed to see.
   *
   * Three fields are withheld from a plain reader: the permission-gated
   * one, the owner-gated one, and `revision_log`. That last is restricted
   * by core's own NodeAccessControlHandler, and it being caught here is
   * the useful part: the filtering honours whatever Drupal says rather
   * than only the denials this test installs.
   */
  public function testInaccessibleFieldIsWithheldAndCounted(): void {
    $result = $this->wrapper->filterClosure(
      $this->closureForHost(),
      $this->reader(),
      NULL,
      TRUE,
    );

    $row = $result['entities'][0];
    $this->assertArrayHasKey('field_open', $row['fields'], 'Unrestricted fields are unaffected.');
    $this->assertArrayNotHasKey(TestFieldAccessHooks::SECRET_FIELD, $row['fields']);
    $this->assertArrayNotHasKey(TestFieldAccessHooks::OWNER_ONLY_FIELD, $row['fields']);
    $this->assertArrayNotHasKey('revision_log', $row['fields'], "Core's own field restrictions are honoured.");
    $this->assertSame(3, $row['redacted_field_count']);
    $this->assertStringNotContainsString('classified value', json_encode($row));
    $this->assertStringNotContainsString('owner only value', json_encode($row));
  }

  /**
   * An entity the caller may not view is dropped, fields or not.
   *
   * Entity-level filtering predates this work, but nothing covered it, and
   * everything else here is layered on top of it being right.
   */
  public function testUnviewableEntityIsDroppedEntirely(): void {
    $unpublished = Node::create([
      'type' => 'article',
      'title' => 'draft',
      'status' => 0,
      'field_open' => 'unpublished value',
    ]);
    $unpublished->save();

    $result = $this->wrapper->filterClosure(
      ['entities' => [$this->row($unpublished)], 'edges' => [], 'missing' => [], 'cycles' => []],
      $this->reader(),
      NULL,
      TRUE,
    );

    $this->assertSame([], $result['entities']);
    $this->assertSame(1, $result['redacted_count']);
    $this->assertStringNotContainsString('unpublished value', json_encode($result));
  }

  /**
   * The bypass permission skips filtering but still varies the response.
   *
   * Reserved for service accounts such as index rebuilders. The response
   * must still declare `user.permissions`, otherwise a bypassing caller's
   * unfiltered payload could be cached and handed to everyone else.
   */
  public function testBypassSkipsFilteringButStillVariesOnPermissions(): void {
    $cacheability = new CacheableMetadata();
    $result = $this->wrapper->filterClosure(
      $this->closureForHost(),
      $this->createUser(['access content', 'view all content graph entities']),
      $cacheability,
      TRUE,
    );

    $fields = $result['entities'][0]['fields'];
    $this->assertArrayHasKey(TestFieldAccessHooks::SECRET_FIELD, $fields);
    $this->assertArrayHasKey(TestFieldAccessHooks::OWNER_ONLY_FIELD, $fields);
    $this->assertSame(0, $result['entities'][0]['redacted_field_count']);
    $this->assertContains(
      'user.permissions',
      $cacheability->getCacheContexts(),
      'A bypassed response still varies on the permission that bypassed it.',
    );
  }

  /**
   * The sensitive-field denylist survives a caller who bypasses access.
   *
   * A different question from access. The denylist is a floor for values
   * that must never leave the site for any caller, so it has to hold even
   * for the bypass permission, which skips field access entirely and is
   * exactly the caller who would otherwise receive a password hash.
   *
   * Uses the shipped default, `pass` on a user, rather than injecting a
   * field name through config: that service is a factory reading its
   * config once at container build, long before a kernel test can write
   * to it, so a config-driven variant would silently test nothing.
   */
  public function testDenylistedFieldSurvivesAccessBypass(): void {
    $account = User::create(['name' => 'redacted subject', 'status' => 1, 'pass' => 'sekrit-password']);
    $account->save();

    $result = $this->wrapper->filterClosure(
      [
        'entities' => [
          [
            'entity_type' => 'user',
            'uuid' => (string) $account->uuid(),
            'bundle' => 'user',
            'label' => $account->label(),
            'content_hash' => str_repeat('b', 64),
          ],
        ],
        'edges' => [],
        'missing' => [],
        'cycles' => [],
      ],
      $this->createUser(['access content', 'view all content graph entities']),
      NULL,
      TRUE,
    );

    $fields = $result['entities'][0]['fields'];
    $this->assertArrayHasKey('pass', $fields, 'The field is still listed, so its absence is not mistaken for emptiness.');
    $this->assertSame(SensitiveFieldRedactor::PLACEHOLDER, $fields['pass']['values']);
    $this->assertStringNotContainsString($account->getPassword() ?? 'sekrit', json_encode($result));
  }

  /**
   * Owner-based field access forces the cache down to per-user.
   *
   * This is the shape field_permissions produces in its "private" mode,
   * where a field is readable by the entity's author rather than by a
   * role. The point is that nothing declares this: the `user` context
   * appears because the access result carried it, so the caching
   * degrades correctly on its own rather than over-sharing.
   */
  public function testOwnerBasedFieldAccessForcesPerUserCaching(): void {
    $cacheability = new CacheableMetadata();
    $this->wrapper->filterClosure($this->closureForHost(), $this->reader(), $cacheability, TRUE);

    $this->assertContains(
      'user',
      $cacheability->getCacheContexts(),
      'An ownership-dependent field decision must make the response vary per user.',
    );
  }

  /**
   * The owner does see the owner-only field.
   *
   * Without this the test above would pass against a field nobody can
   * ever read, which would prove nothing about ownership.
   */
  public function testOwnerSeesTheirOwnRestrictedField(): void {
    $owner = $this->createUser(['access content']);
    $owned = Node::create([
      'type' => 'article',
      'title' => 'owned',
      'status' => 1,
      'uid' => $owner->id(),
      TestFieldAccessHooks::OWNER_ONLY_FIELD => 'visible to owner',
    ]);
    $owned->save();

    $result = $this->wrapper->filterClosure(
      ['entities' => [$this->row($owned)], 'edges' => [], 'missing' => [], 'cycles' => []],
      $owner,
      NULL,
      TRUE,
    );

    $fields = $result['entities'][0]['fields'];
    $this->assertSame('visible to owner', $fields[TestFieldAccessHooks::OWNER_ONLY_FIELD]['values'][0]['value']);
  }

  /**
   * An edge produced by an unreadable reference field is dropped.
   *
   * The leak this closes: reference values never appear in the field
   * payload, so filtering fields alone would leave a restricted field
   * still naming every entity it points at.
   */
  public function testEdgeFromInaccessibleReferenceFieldIsDropped(): void {
    $closure = $this->closureWithSecretEdge();

    $denied = $this->wrapper->filterClosure($closure, $this->reader());
    $this->assertSame([], $denied['edges'], 'A restricted reference field must not disclose its target.');

    $allowed = $this->wrapper->filterClosure($closure, $this->privilegedReader());
    $this->assertCount(1, $allowed['edges'], 'A permitted caller still sees the edge.');
  }

  /**
   * An edge whose field name is synthetic is not dropped.
   *
   * Providers invent field names for references found inside blobs and
   * rich text. Those cannot be access-checked, and denying them would
   * silently strip embeds from every closure.
   */
  public function testEdgeWithSyntheticFieldNameSurvives(): void {
    $closure = $this->closureWithSecretEdge();
    $closure['edges'][0]['field_name'] = 'cohesion_json_embed';

    $result = $this->wrapper->filterClosure($closure, $this->reader());
    $this->assertCount(1, $result['edges']);
  }

  /**
   * Cacheability comes from the access decisions themselves.
   *
   * `user.permissions` is present because the test hook gated its denial
   * on a permission, and the node's cache tag is present because the row
   * was built from that entity. Neither is declared anywhere in the
   * wrapper, which is the point.
   */
  public function testAccessCacheabilityBubblesIntoTheCallersMetadata(): void {
    $cacheability = new CacheableMetadata();
    $this->wrapper->filterClosure($this->closureForHost(), $this->reader(), $cacheability, TRUE);

    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
    $this->assertContains('node:' . $this->node->id(), $cacheability->getCacheTags());
  }

  /**
   * Entities are loaded per type, not per entity.
   *
   * The wrapper previously issued one loadByProperties() per row, so a
   * closure of N entities cost N queries. Ten nodes must not cost ten
   * loads.
   */
  public function testEntitiesAreLoadedInOneQueryPerType(): void {
    $rows = [];
    for ($i = 0; $i < 10; $i++) {
      $node = Node::create(['type' => 'article', 'title' => 'bulk ' . $i, 'status' => 1]);
      $node->save();
      $rows[] = $this->row($node);
    }
    // Saving warms nothing relevant, but the entity static cache would
    // hide the very thing under test, so it is cleared first.
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();

    Database::startLog('closure');
    $this->wrapper->filterClosure(
      ['entities' => $rows, 'edges' => [], 'missing' => [], 'cycles' => []],
      $this->reader(),
    );
    $queries = Database::getLog('closure');

    $entityQueries = array_filter(
      $queries,
      static fn (array $q): bool => stripos((string) $q['query'], 'node_field_data') !== FALSE,
    );
    $this->assertLessThan(
      10,
      count($entityQueries),
      'Ten rows must not cost ten separate entity lookups.',
    );
  }

  /**
   * A row whose entity no longer exists is dropped, not fatal.
   */
  public function testRowForDeletedEntityIsRedacted(): void {
    $row = $this->row($this->node);
    $this->node->delete();

    $result = $this->wrapper->filterClosure(
      ['entities' => [$row], 'edges' => [], 'missing' => [], 'cycles' => []],
      $this->reader(),
    );

    $this->assertSame([], $result['entities']);
    $this->assertSame(1, $result['redacted_count']);
  }

  /**
   * Helper: a closure containing only the host node.
   */
  private function closureForHost(): array {
    return [
      'entities' => [$this->row($this->node)],
      'edges' => [],
      'missing' => [],
      'cycles' => [],
    ];
  }

  /**
   * Helper: host plus target, joined by an edge on the restricted field.
   */
  private function closureWithSecretEdge(): array {
    return [
      'entities' => [$this->row($this->node), $this->row($this->secretTarget)],
      'edges' => [[
        'source_entity_type' => 'node',
        'source_uuid' => (string) $this->node->uuid(),
        'target_entity_type' => 'node',
        'target_uuid' => (string) $this->secretTarget->uuid(),
        'field_name' => TestFieldAccessHooks::SECRET_REFERENCE_FIELD,
        'field_type' => 'entity_reference',
        'delta' => 0,
        'edge_kind' => 'entity_reference',
      ],
      ],
      'missing' => [],
      'cycles' => [],
    ];
  }

  /**
   * Helper: the projection row shape for an entity.
   */
  private function row(Node $node): array {
    return [
      'entity_type' => 'node',
      'uuid' => (string) $node->uuid(),
      'bundle' => 'article',
      'label' => $node->label(),
      'content_hash' => str_repeat('a', 64),
    ];
  }

  /**
   * Helper: an account that may view content but not the secret fields.
   */
  private function reader(): User {
    return $this->createUser(['access content']);
  }

  /**
   * Helper: an account that may also view the secret fields.
   */
  private function privilegedReader(): User {
    return $this->createUser(['access content', TestFieldAccessHooks::PERMISSION]);
  }

  /**
   * Helper: adds a field to the article bundle.
   */
  private function createField(string $name, string $type): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
      'settings' => $type === 'entity_reference' ? ['target_type' => 'node'] : [],
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => $name,
    ])->save();
  }

}
