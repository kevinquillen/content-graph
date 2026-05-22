<?php

declare(strict_types=1);

namespace Drupal\content_graph\Controller;

use Drupal\content_graph\GraphDatabaseInterface;
use Drupal\content_graph\GraphLiveIndexerInterface;
use Drupal\content_graph\GraphNormalizer;
use Drupal\content_graph\GraphTraversalInterface;
use Drupal\content_graph\SensitiveFieldRedactor;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Renders content graph previews for entity local tasks.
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
   */
  public function __construct(
    private readonly GraphLiveIndexerInterface $graphLiveIndexer,
    private readonly GraphTraversalInterface $graphTraversal,
    private readonly GraphDatabaseInterface $graphDatabase,
    private readonly GraphNormalizer $graphNormalizer,
    private readonly SensitiveFieldRedactor $redactor,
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
      // Surface the underlying error as JSON instead of letting Drupal
      // render the HTML exception page; the panel only knows how to
      // display JSON and otherwise gets stuck on "Loading...".
      return new JsonResponse([
        'error' => 'Failed to load entity.',
        'detail' => $e->getMessage(),
        'entity_type' => $entity_type,
        'uuid' => $uuid,
      ], 500);
    }

    $row = $this->graphDatabase->rows('content_graph_entity', [
      'entity_type' => $entity_type,
      'uuid' => $uuid,
    ])[0] ?? NULL;

    if (!$entity instanceof EntityInterface && $row === NULL) {
      throw new NotFoundHttpException();
    }

    try {
      $normalized = $entity instanceof EntityInterface
        ? $this->redactor->redactNormalizedPayload($this->graphNormalizer->normalize($entity))
        : NULL;
    }
    catch (\Throwable $e) {
      $normalized = ['error' => $e->getMessage()];
    }

    $payload = [
      'schema' => 'drupal-content-graph-entity/v1',
      'entity_type' => $entity_type,
      'uuid' => $uuid,
      'exists' => $entity instanceof EntityInterface,
      'graph_row' => $row,
      'fields' => $entity instanceof ContentEntityInterface ? $this->readableFields($entity) : NULL,
      'outgoing_edges' => $this->graphDatabase->rows(
        'content_graph_edge',
        ['source_entity_type' => $entity_type, 'source_uuid' => $uuid],
        ['field_name' => 'ASC', 'delta' => 'ASC'],
      ),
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
    return \Drupal::service('entity.repository')->loadEntityByUuid($entity_type, $uuid);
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
      if ($this->redactor->isRedacted($field_name)) {
        $fields[$field_name] = SensitiveFieldRedactor::PLACEHOLDER;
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
   * Renders the graph preview for one supported entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The route entity to preview.
   *
   * @return array
   *   The graph preview render array.
   */
  private function buildEntityPreview(EntityInterface $entity): array {
    $this->graphLiveIndexer->indexDependencyClosure($entity);

    $roots = [[
      'entity_type' => $entity->getEntityTypeId(),
      'uuid' => (string) $entity->uuid(),
    ],
    ];
    $closure = $this->graphTraversal->dependencyClosure($roots);
    $preview = [
      'schema' => 'drupal-content-graph-preview/v1',
      'roots' => $roots,
      'entities' => $closure['entities'],
      'edges' => $closure['edges'],
      'assets' => [],
      'missing' => $closure['missing'],
      'warnings' => [],
    ];

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-graph-preview']],
      // The live indexer must run on every page load so missing references
      // get backfilled. Caching the render output would skip that walk.
      '#cache' => ['max-age' => 0],
      '#attached' => [
        'library' => ['content_graph/preview'],
        'drupalSettings' => [
          'contentGraphPreview' => [
            'content-graph-entity-preview' => $this->visualizationData($preview),
          ],
        ],
      ],
      'summary' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Summary'),
        '#items' => [
          $this->t('@count entities', ['@count' => count($preview['entities'])]),
          $this->t('@count edges', ['@count' => count($preview['edges'])]),
          $this->t('@count missing dependencies', ['@count' => count($preview['missing'])]),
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
    $this->graphLiveIndexer->indexDependencyClosure($entity);
    $roots = [[
      'entity_type' => $entity->getEntityTypeId(),
      'uuid' => (string) $entity->uuid(),
    ]];
    $closure = $this->graphTraversal->dependencyClosure($roots);
    $preview = [
      'schema' => 'drupal-content-graph-preview/v1',
      'roots' => $roots,
      'entities' => $closure['entities'],
      'edges' => $closure['edges'],
      'assets' => [],
      'missing' => $closure['missing'],
      'warnings' => [],
    ];
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-graph-preview']],
      '#cache' => ['max-age' => 0],
      'value' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#attributes' => ['class' => ['content-graph-preview__json-page']],
        '#value' => json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      ],
    ];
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
    $nodes = [];
    foreach ($preview['entities'] as $entity) {
      $key = $entity['entity_type'] . ':' . $entity['uuid'];
      $nodes[$key] = [
        'id' => $key,
        'label' => $entity['label'] ?: $key,
        'type' => $entity['entity_type'],
        // drupal_id powers the click-to-follow navigation; without it
        // there is no canonical URL to navigate to.
        'drupalId' => isset($entity['drupal_id']) ? (string) $entity['drupal_id'] : NULL,
        // graphUrl is built via Drupal's URL generator so entity types
        // with quirky link templates (e.g. media's /media/{media}/edit)
        // resolve correctly. The JS uses this verbatim and never
        // constructs paths from drupalId itself.
        'graphUrl' => $this->graphUrlForEntity($entity['entity_type'], $entity['drupal_id'] ?? NULL),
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
    ];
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
      return \Drupal\Core\Url::fromRoute(
        "entity.{$entityType}.content_graph",
        [$entityType => $drupalId],
      )->toString();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
