<?php

declare(strict_types=1);

namespace Drupal\content_graph\Controller;

use Drupal\Core\Url;
use Drupal\layout_builder\Section;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\content_graph\Access\GraphAccessWrapper;
use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\GraphLiveIndexerInterface;
use Drupal\content_graph\GraphNormalizer;
use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph\LayoutPositionCache;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Utility\Error;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Renders content graph previews for entity local tasks.
 *
 * The JSON endpoints take an entity type and UUID straight from the path,
 * so unlike the local-task pages they get no `_entity_access` check from
 * the router. Every entity, field and edge they return is filtered here
 * through the same GraphAccessWrapper the Content Graph API uses, and an
 * entity the viewer cannot see is reported as not found rather than
 * forbidden, so the response does not confirm that it exists.
 */
final class ContentGraphEntityPreviewController extends ControllerBase {

  /**
   * Constructs an entity graph preview controller.
   *
   * @param \Drupal\content_graph\GraphLiveIndexerInterface $graphLiveIndexer
   *   The live graph indexer.
   * @param \Drupal\content_graph\GraphTraversalInterface $graphTraversal
   *   The graph traversal service.
   * @param \Drupal\content_graph\GraphDatabaseInterface $graphDatabase
   *   The graph database gateway.
   * @param \Drupal\content_graph\GraphNormalizer $graphNormalizer
   *   The graph normalizer.
   * @param \Drupal\content_graph\SensitiveFieldRedactor $redactor
   *   Denylist-based redactor for fields that must never leave the server.
   * @param \Drupal\content_graph\LayoutPositionCache $layoutCache
   *   The layout position cache.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   * @param \Drupal\content_graph\Access\GraphAccessWrapper $access
   *   Filters entities, fields and edges to what the viewer may see.
   */
  public function __construct(
    private readonly GraphLiveIndexerInterface $graphLiveIndexer,
    private readonly GraphTraversalInterface $graphTraversal,
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly GraphNormalizer $graphNormalizer,
    private readonly SensitiveFieldRedactor $redactor,
    private readonly LayoutPositionCache $layoutCache,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly GraphAccessWrapper $access,
  ) {
  }

  /**
   * Creates the controller from the service container.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   *
   * @return static
   *   The entity graph preview controller.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.live_indexer'),
      $container->get('content_graph.traversal'),
      $container->get('content_graph.database'),
      $container->get('content_graph.normalizer'),
      $container->get('content_graph.sensitive_field_redactor'),
      $container->get('content_graph.layout_position_cache'),
      $container->get('entity.repository'),
      $container->get('content_graph.access_wrapper'),
    );
  }

  /**
   * Renders the graph preview for any content entity.
   *
   * Used by the route subscriber's dynamic
   * entity.{entity_type}.content_graph routes. The upcast entity arrives on
   * the Request under the attribute named after its entity type ID, e.g.
   * `node`, `media`, `taxonomy_term`, so we resolve it from the request
   * rather than declaring a parameter per type.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   * @param string $entity_type_id
   *   The entity type ID, injected from the route defaults.
   *
   * @return array
   *   The graph preview render array.
   */
  public function entity(Request $request, string $entity_type_id): array {
    $entity = $request->attributes->get($entity_type_id);
    if (!$entity instanceof EntityInterface) {
      throw new NotFoundHttpException();
    }
    return $this->buildEntityPreview($entity);
  }

  /**
   * Returns the JSON payload for one graph entity.
   *
   * Triggered from the graph visualization when a node is clicked. Combines
   * the canonical content_graph_entity row, the outgoing edges, asset
   * metadata for files, and the normalized scalar field payload used to
   * compute the content hash.
   *
   * @param string $entity_type
   *   The entity type ID derived from the route.
   * @param string $uuid
   *   The entity UUID derived from the route.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The entity JSON response, or 404 when the entity cannot be located.
   */
  public function entityJson(string $entity_type, string $uuid): JsonResponse {
    if (!$this->entityTypeManager()->hasDefinition($entity_type)) {
      throw new NotFoundHttpException();
    }
    try {
      $entity = $this->loadEntityForPanel($entity_type, $uuid);
    }
    catch (\Throwable $e) {
      // Answer in JSON instead of letting Drupal render the HTML exception
      // page; the panel only knows how to display JSON and otherwise gets
      // stuck on "Loading...". The exception itself goes to the log only,
      // since its message can name tables, paths and modules.
      Error::logException($this->getLogger('content_graph'), $e);

      return new JsonResponse([
        'error' => 'Failed to load entity.',
        'entity_type' => $entity_type,
        'uuid' => $uuid,
      ], 500);
    }

    $account = $this->currentUser();
    if ($entity instanceof EntityInterface && !$this->access->canViewEntity($entity, $account)) {
      throw new NotFoundHttpException();
    }

    $row = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entity_type,
      'uuid' => $uuid,
    ])[0] ?? NULL;

    // A row with no entity behind it outlived a hard delete. There is
    // nothing left to check access against, so only the bypass sees it.
    if (!$entity instanceof EntityInterface && ($row === NULL || !$this->access->hasBypass($account))) {
      throw new NotFoundHttpException();
    }

    // The stored document carries every field value, unfiltered, and
    // `normalized` below already serves the same data filtered.
    if (is_array($row)) {
      unset($row['document']);
    }

    try {
      $normalized = $entity instanceof EntityInterface
        ? $this->redactor->redactNormalizedPayload($this->graphNormalizer->normalize($entity))
        : NULL;
    }
    catch (\Throwable $e) {
      Error::logException($this->getLogger('content_graph'), $e);
      $normalized = ['error' => 'Failed to normalize entity.'];
    }

    if ($entity instanceof ContentEntityInterface && is_array($normalized['fields'] ?? NULL)) {
      $normalized['fields'] = array_filter(
        $normalized['fields'],
        fn (string $fieldName): bool => $this->access->canViewField($entity, $fieldName, $account),
        ARRAY_FILTER_USE_KEY,
      );
    }

    $payload = [
      'schema' => 'drupal-content-graph-entity/v1',
      'entity_type' => $entity_type,
      'uuid' => $uuid,
      'exists' => $entity instanceof EntityInterface,
      'graph_row' => $row,
      'fields' => $entity instanceof ContentEntityInterface ? $this->readableFields($entity) : NULL,
      'outgoing_edges' => $this->visibleOutgoingEdges($entity_type, $uuid),
      'asset' => $entity_type === 'file'
        ? ($this->graphDatabase->rows('content_graph_asset', ['file_uuid' => $uuid])[0] ?? NULL)
        : NULL,
      'normalized' => $normalized,
    ];

    $response = new JsonResponse($payload, 200, [], FALSE);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return $response;
  }

  /**
   * Returns the entity's outgoing edges the viewer may see.
   *
   * Filtered as a one-hop closure so the rules match the graph endpoints
   * exactly: an edge survives only when the viewer can read the field that
   * produced it and can view the entity at its far end.
   */
  private function visibleOutgoingEdges(string $entityType, string $uuid): array {
    $edges = $this->graphDatabase->rows(
      'content_graph_edge',
      ['source_entity_type' => $entityType, 'source_uuid' => $uuid],
      ['field_name' => 'ASC', 'delta' => 'ASC'],
    );

    $rows = [['entity_type' => $entityType, 'uuid' => $uuid]];
    foreach ($edges as $edge) {
      $rows[] = [
        'entity_type' => (string) ($edge['target_entity_type'] ?? ''),
        'uuid' => (string) ($edge['target_uuid'] ?? ''),
      ];
    }

    $filtered = $this->access->filterClosure(
      ['entities' => $rows, 'edges' => $edges, 'missing' => [], 'cycles' => []],
      $this->currentUser(),
    );

    return $filtered['edges'];
  }

  /**
   * Loads an entity for the panel, tolerating non-queryable uuid keys.
   *
   * Mirrors the resilience in ContentPackageBuilder::loadChunkByUuid:
   * entity types whose uuid is not a queryable storage property throw
   * QueryException from the SQL Tables joiner. Fall back to the
   * EntityRepository's per-uuid loader in that case.
   */
  private function loadEntityForPanel(string $entity_type, string $uuid): ?EntityInterface {
    $storage = $this->entityTypeManager()->getStorage($entity_type);
    $uuidKey = $this->entityTypeManager()->getDefinition($entity_type)->getKey('uuid');
    if ($uuidKey !== FALSE && $uuidKey !== '') {
      try {
        $entities = $storage->loadByProperties([$uuidKey => $uuid]);
        $entity = reset($entities);
        if ($entity instanceof EntityInterface) {
          return $entity;
        }
      }
      catch (\Throwable) {
        // Fall through to the per-uuid loader.
      }
    }
    return $this->entityRepository->loadEntityByUuid($entity_type, $uuid);
  }

  /**
   * Builds a human-readable field map for the JSON panel.
   *
   * Reference field types (entity_reference, file, image, link, etc.) are
   * deliberately omitted because they appear under outgoing_edges. Single
   * value items collapse to their scalar; multi-value items stay as arrays;
   * complex item structures (e.g. text_with_summary) keep their keys minus
   * the noisy `format` / `processed` properties.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to flatten.
   *
   * @return array
   *   Field values keyed by field name.
   */
  private function readableFields(ContentEntityInterface $entity): array {
    static $reference_field_types = [
      'entity_reference',
      'entity_reference_revisions',
      'file',
      'image',
      'link',
    ];

    $fields = [];
    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if (!$entity->hasField($field_name) || $definition->isComputed()) {
        continue;
      }
      if (in_array($definition->getType(), $reference_field_types, TRUE)) {
        continue;
      }
      if (!$this->access->canViewField($entity, $field_name, $this->currentUser())) {
        continue;
      }
      if ($this->redactor->isRedacted($field_name)) {
        $fields[$field_name] = SensitiveFieldRedactor::PLACEHOLDER;
        continue;
      }
      // layout_section items contain a Section value object whose
      // properties are private, so json_encode would emit "{}".
      // Convert through the Section API into a clean structure.
      if ($definition->getType() === 'layout_section') {
        $fields[$field_name] = $this->readableLayoutSection($entity->get($field_name));
        continue;
      }
      $items = $entity->get($field_name);
      $values = [];
      foreach ($items as $item) {
        $value = $item->getValue();
        unset($value['format'], $value['processed']);
        if (count($value) === 1 && array_key_exists('value', $value)) {
          $value = $value['value'];
        }
        $values[] = $value;
      }
      if ($values === []) {
        continue;
      }
      $fields[$field_name] = count($values) === 1 ? $values[0] : $values;
    }
    ksort($fields);
    return $fields;
  }

  /**
   * Renders a layout_section field as a readable structure.
   *
   * Walks each Section value object through its public API so the JSON
   * panel sees real layout data instead of an empty "{}" emitted by
   * json_encode against Section's private properties. Guards on
   * class_exists so the main module remains decoupled from
   * layout_builder being installed.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $items
   *   The layout_section field item list to render.
   *
   * @return list<array<string, mixed>>
   *   A list of section descriptors keyed by layout metadata and components.
   */
  private function readableLayoutSection(FieldItemListInterface $items): array {
    if (!class_exists(Section::class)) {
      return [];
    }
    $sections = [];
    foreach ($items as $item) {
      $value = $item->getValue();
      $section = $value['section'] ?? NULL;
      if (!$section instanceof Section) {
        continue;
      }
      $components = [];
      foreach ($section->getComponents() as $uuid => $component) {
        $components[] = [
          'uuid' => $uuid,
          'plugin_id' => $component->getPluginId(),
          'region' => $component->getRegion(),
          'weight' => $component->getWeight(),
          'configuration' => $component->get('configuration') ?? [],
        ];
      }
      $sections[] = [
        'layout_id' => $section->getLayoutId(),
        'layout_settings' => $section->getLayoutSettings(),
        'components' => $components,
      ];
    }
    return $sections;
  }

  /**
   * Renders the graph preview for one supported entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The route entity to preview.
   *
   * @return array
   *   The graph preview render array.
   */
  private function buildEntityPreview(EntityInterface $entity): array {
    // The page renders a small shell: a container + a closure URL.
    // The closure JSON (potentially hundreds of KB on a content-rich
    // site) is fetched lazily by the JS so the page itself stays small
    // and the live-indexer walk happens against the JSON endpoint
    // where the browser ETag short-circuits subsequent loads.
    $closureUrl = Url::fromRoute(
      'content_graph.entity_closure_graph_json',
      [
        'entity_type' => $entity->getEntityTypeId(),
        'uuid' => (string) $entity->uuid(),
      ],
    )->toString();

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-graph-preview']],
      '#cache' => ['max-age' => 0],
      '#attached' => [
        'library' => ['content_graph/preview'],
        'drupalSettings' => [
          'contentGraphPreview' => [
            'content-graph-entity-preview' => [
              'closureUrl' => $closureUrl,
              'mode' => 'graph',
            ],
          ],
        ],
      ],
      'summary' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['content-graph-preview__summary'],
          'data-cg-summary' => 'true',
        ],
      ],
      'graph' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'content-graph-entity-preview',
          'class' => ['content-graph-preview__graph'],
          'aria-label' => $this->t('Content dependency graph'),
        ],
      ],
    ];
  }

  /**
   * Renders the closure as raw JSON in its own tab.
   *
   * Symmetric to entity() above. Lives on its own local task so the
   * "Content graph" tab can stay focused on the visualization while
   * the raw closure stays available for debugging or copy-paste.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   * @param string $entity_type_id
   *   The entity type ID, injected from the route defaults.
   *
   * @return array
   *   A render array.
   */
  public function entityContentJson(Request $request, string $entity_type_id): array {
    $entity = $request->attributes->get($entity_type_id);
    if (!$entity instanceof EntityInterface) {
      throw new NotFoundHttpException();
    }
    // Lazy-load the same way the graph tab does: empty <pre> + URL.
    $closureUrl = Url::fromRoute(
      'content_graph.entity_closure_raw_json',
      [
        'entity_type' => $entity->getEntityTypeId(),
        'uuid' => (string) $entity->uuid(),
      ],
    )->toString();
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-graph-preview']],
      '#cache' => ['max-age' => 0],
      '#attached' => [
        'library' => ['content_graph/preview'],
        'drupalSettings' => [
          'contentGraphPreview' => [
            'content-graph-entity-json' => [
              'closureUrl' => $closureUrl,
              'mode' => 'json',
            ],
          ],
        ],
      ],
      'value' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#attributes' => [
          'id' => 'content-graph-entity-json',
          'class' => ['content-graph-preview__json-page'],
        ],
        '#value' => $this->t('Loading…'),
      ],
    ];
  }

  /**
   * Returns the closure visualization data for the graph tab.
   *
   * Serves the data the per-entity content-graph page used to embed in
   * the rendered HTML. Splitting it out lets the page itself render
   * tiny and lets the browser cache the heavy closure JSON via ETag:
   * subsequent visits return 304 with no body when nothing changed.
   */
  public function entityClosureGraphJson(Request $request, string $entity_type, string $uuid): Response {
    [$preview, $etag] = $this->computeClosureForEndpoint($entity_type, $uuid);
    $payload = $this->visualizationData($preview);
    // The hash inside $etag is wrapped in quotes ("…"); strip them so
    // the client gets a plain 64-char SHA-256 it can use as the layout
    // cache key without having to parse the ETag header itself.
    $hash = trim($etag, '"');
    $payload['layoutHash'] = $hash;
    $cached = $this->layoutCache->get($hash);
    if ($cached !== NULL) {
      $payload['cachedPositions'] = $cached;
    }
    return $this->jsonWithEtag($request, $etag, $payload);
  }

  /**
   * Returns the raw closure preview for the Content JSON tab.
   *
   * Same closure computation as the graph endpoint; different output
   * shape (the raw dependencyClosure result rather than the JS
   * visualization payload).
   */
  public function entityClosureRawJson(Request $request, string $entity_type, string $uuid): Response {
    [$preview, $etag] = $this->computeClosureForEndpoint($entity_type, $uuid);
    return $this->jsonWithEtag($request, $etag, $preview);
  }

  /**
   * Shared closure computation for both endpoints.
   *
   * @return array{0: array, 1: string}
   *   [preview payload, ETag string].
   */
  private function computeClosureForEndpoint(string $entity_type, string $uuid): array {
    if (!$this->entityTypeManager()->hasDefinition($entity_type)) {
      throw new NotFoundHttpException();
    }
    $entity = $this->loadEntityForPanel($entity_type, $uuid);
    if (!$entity instanceof EntityInterface || !$this->access->canViewEntity($entity, $this->currentUser())) {
      throw new NotFoundHttpException();
    }

    $this->graphLiveIndexer->indexDependencyClosure($entity);
    $roots = [[
      'entity_type' => $entity->getEntityTypeId(),
      'uuid' => (string) $entity->uuid(),
    ],
    ];
    $closure = $this->access->filterClosure(
      $this->graphTraversal->dependencyClosure($roots),
      $this->currentUser(),
      roots: $roots,
    );
    $preview = [
      'schema' => 'drupal-content-graph-preview/v1',
      'roots' => $roots,
      'entities' => $closure['entities'],
      'edges' => $closure['edges'],
      'assets' => [],
      'missing' => $closure['missing'],
      'warnings' => [],
      'redacted_count' => $closure['redacted_count'],
    ];

    // ETag is the SHA-256 of the whole filtered payload. Any entity in the
    // closure mutating its hash changes it, which invalidates the browser
    // cache automatically. It covers the payload rather than a summary of
    // it because what a viewer may see can change the edges or missing
    // entries while leaving the entity set alone: hashing only the
    // entities let a viewer who lost access to a field revalidate against
    // a copy that still showed the edge it produced. The traversal returns
    // everything in a stable order, so equal payloads hash equally.
    $etag = '"' . hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR)) . '"';
    return [$preview, $etag];
  }

  /**
   * Builds a JsonResponse honoring the request's If-None-Match header.
   */
  private function jsonWithEtag(Request $request, string $etag, array $payload): Response {
    if ($request->headers->get('If-None-Match') === $etag) {
      return new Response('', 304, ['ETag' => $etag]);
    }
    $response = new JsonResponse($payload);
    $response->headers->set('ETag', $etag);
    return $response;
  }

  /**
   * Builds graph data for the browser renderer.
   *
   * @param array $preview
   *   The export preview payload.
   *
   * @return array
   *   Nodes and edges formatted for JavaScript rendering.
   */
  private function visualizationData(array $preview): array {
    // Inline (non-reusable) block_content entities have no
    // independently-accessible canonical page: Drupal core's
    // BlockContentAccessControlHandler denies view access on
    // non-reusable blocks, so the entity.block_content.content_graph
    // local task returns 403. Compute the exclusion set once so
    // graphUrlForEntity can skip those rows without an N+1 load.
    $inlineBlockIds = $this->nonReusableBlockIds($preview['entities']);
    $nodes = [];
    foreach ($preview['entities'] as $entity) {
      $key = $entity['entity_type'] . ':' . $entity['uuid'];
      $drupalId = $entity['drupal_id'] ?? NULL;
      $isInlineBlock = $entity['entity_type'] === 'block_content'
        && $drupalId !== NULL
        && isset($inlineBlockIds[(string) $drupalId]);
      $nodes[$key] = [
        'id' => $key,
        'label' => $entity['label'] ?: $key,
        'type' => $entity['entity_type'],
        // drupal_id powers the click-to-follow navigation; without it
        // there is no canonical URL to navigate to.
        'drupalId' => $drupalId === NULL ? NULL : (string) $drupalId,
        // graphUrl is built via Drupal's URL generator so entity types
        // with quirky link templates (e.g. media's /media/{media}/edit)
        // resolve correctly. The JS uses this verbatim and never
        // constructs paths from drupalId itself. Inline blocks get
        // NULL so the panel hides "View graph from here" instead of
        // linking to a 403.
        'graphUrl' => $isInlineBlock ? NULL : $this->graphUrlForEntity($entity['entity_type'], $drupalId),
        'missing' => FALSE,
      ];
    }
    foreach ($preview['missing'] as $missing) {
      $uuid = $missing['target_uuid'] ?? $missing['target_id'] ?? 'unknown';
      $key = $missing['target_entity_type'] . ':' . $uuid;
      $nodes[$key] = [
        'id' => $key,
        'label' => $key,
        'type' => $missing['target_entity_type'],
        'drupalId' => NULL,
        'graphUrl' => NULL,
        'missing' => TRUE,
      ];
    }

    $edges = [];
    foreach ($preview['edges'] as $edge) {
      $target = $edge['target_uuid'] ?? $edge['target_id'] ?? 'unknown';
      $edges[] = [
        'source' => $edge['source_entity_type'] . ':' . $edge['source_uuid'],
        'target' => $edge['target_entity_type'] . ':' . $target,
        'label' => $edge['field_name'],
      ];
    }
    $root = $preview['roots'][0] ?? NULL;
    return [
      'nodes' => array_values($nodes),
      'edges' => $edges,
      'root' => $root === NULL ? NULL : [
        'id' => $root['entity_type'] . ':' . $root['uuid'],
      ],
      'entityTypeLabels' => $this->entityTypeLabels($nodes),
    ];
  }

  /**
   * Builds a machine-name to human label map for the closure entity types.
   *
   * The legend renders the human labels; machine names remain in node.type
   * for CSS and variable lookups.
   */
  private function entityTypeLabels(array $nodes): array {
    $seen = [];
    foreach ($nodes as $node) {
      $type = $node['type'] ?? '';
      if ($type === '' || isset($seen[$type])) {
        continue;
      }
      $seen[$type] = TRUE;
    }
    $labels = [];
    foreach (array_keys($seen) as $type) {
      try {
        $def = $this->entityTypeManager()->getDefinition($type, FALSE);
      }
      catch (\Throwable) {
        $def = NULL;
      }
      $labels[$type] = $def === NULL ? $type : (string) $def->getLabel();
    }
    return $labels;
  }

  /**
   * Returns a map of block_content drupal ids that are NOT reusable.
   *
   * Loads every block_content row in the closure in one shot and
   * returns the ones whose `reusable` field is FALSE. Cheaper than
   * loading them lazily inside graphUrlForEntity, which would do
   * one DB roundtrip per inline block.
   *
   * @param array $entities
   *   The entities array from the closure preview.
   *
   * @return array<string, true>
   *   Keys are non-reusable block_content drupal ids (as strings).
   */
  private function nonReusableBlockIds(array $entities): array {
    $ids = [];
    foreach ($entities as $entity) {
      if (($entity['entity_type'] ?? '') !== 'block_content') {
        continue;
      }
      $drupalId = $entity['drupal_id'] ?? NULL;
      if ($drupalId !== NULL && $drupalId !== '') {
        $ids[] = $drupalId;
      }
    }
    if ($ids === []) {
      return [];
    }
    try {
      $blocks = $this->entityTypeManager()->getStorage('block_content')->loadMultiple($ids);
    }
    catch (\Throwable) {
      return [];
    }
    $nonReusable = [];
    foreach ($blocks as $block) {
      if (!$block instanceof ContentEntityInterface || !$block->hasField('reusable')) {
        continue;
      }
      if (!(bool) $block->get('reusable')->value) {
        $nonReusable[(string) $block->id()] = TRUE;
      }
    }
    return $nonReusable;
  }

  /**
   * Builds the per-entity content-graph URL via Drupal's URL generator.
   *
   * Entity types use different canonical link templates (node has
   * `/node/{node}`, media has `/media/{media}/edit`, etc.), and the
   * route subscriber mounts /content-graph as a suffix. Resolving via
   * the registered route name guarantees the URL matches whatever the
   * router actually serves.
   */
  private function graphUrlForEntity(string $entityType, mixed $drupalId): ?string {
    if ($drupalId === NULL || $drupalId === '') {
      return NULL;
    }
    try {
      return Url::fromRoute(
        "entity.{$entityType}.content_graph",
        [$entityType => $drupalId],
      )->toString();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
