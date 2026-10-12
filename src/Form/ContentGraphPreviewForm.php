<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\Core\Url;
use Drupal\content_graph\Access\GraphAccessWrapper;
use Drupal\content_graph\GraphLiveIndexerInterface;
use Drupal\content_graph\GraphTraversalInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides an administrative content graph dependency preview form.
 *
 * The root is chosen by typing an ID, so nothing upstream has checked the
 * viewer can see it. A root they cannot view is reported exactly like one
 * that does not exist, and the closure is filtered through the same
 * GraphAccessWrapper as the preview endpoints and the API.
 */
final class ContentGraphPreviewForm extends FormBase {

  /**
   * Constructs a content graph preview form.
   *
   * @param \Drupal\content_graph\GraphLiveIndexerInterface $graphLiveIndexer
   *   The live graph indexer.
   * @param \Drupal\content_graph\GraphTraversalInterface $graphTraversal
   *   The graph traversal service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\content_graph\Access\GraphAccessWrapper $access
   *   Filters the previewed closure to what the viewer may see.
   */
  public function __construct(
    protected GraphLiveIndexerInterface $graphLiveIndexer,
    protected GraphTraversalInterface $graphTraversal,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GraphAccessWrapper $access,
  ) {
  }

  /**
   * Creates the form object from the service container.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   *
   * @return static
   *   The content graph preview form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('content_graph.live_indexer'),
      $container->get('content_graph.traversal'),
      $container->get('entity_type.manager'),
      $container->get('content_graph.access_wrapper'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_preview_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['controls'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Preview dependencies'),
    ];
    $form['controls']['entity_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Entity type'),
      '#options' => $this->entityTypeOptions(),
      '#default_value' => $form_state->getValue('entity_type', 'node'),
      '#required' => TRUE,
    ];
    $form['controls']['identifier'] = [
      '#type' => 'textfield',
      '#title' => $this->t('UUID or ID'),
      '#default_value' => $form_state->getValue('identifier', ''),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];
    $form['controls']['max_depth'] = [
      '#type' => 'number',
      '#title' => $this->t('Max depth'),
      '#default_value' => $form_state->getValue('max_depth', 50),
      '#min' => 1,
      '#max' => 200,
      '#required' => TRUE,
    ];
    $form['controls']['index_root'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Index root before preview'),
      '#default_value' => $form_state->getValue('index_root', TRUE),
    ];
    $form['controls']['actions'] = [
      '#type' => 'actions',
    ];
    $form['controls']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Preview graph'),
      '#button_type' => 'primary',
    ];

    if ($preview = $form_state->get('content_graph_preview')) {
      $form['preview'] = $this->buildPreview($preview);
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $entity_type = (string) $form_state->getValue('entity_type');
    if (!$this->entityTypeManager->hasDefinition($entity_type)) {
      $form_state->setErrorByName('entity_type', $this->t('The selected entity type does not exist.'));
      return;
    }
    if (!$this->loadViewableEntity($entity_type, (string) $form_state->getValue('identifier'))) {
      $form_state->setErrorByName('identifier', $this->t('No entity was found for the selected type and identifier.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $entity_type = (string) $form_state->getValue('entity_type');
    $entity = $this->loadViewableEntity($entity_type, (string) $form_state->getValue('identifier'));
    if (!$entity) {
      return;
    }

    if ((bool) $form_state->getValue('index_root')) {
      $this->graphLiveIndexer->indexDependencyClosure($entity, (int) $form_state->getValue('max_depth'));
    }

    $roots = [[
      'entity_type' => $entity_type,
      'uuid' => (string) $entity->uuid(),
    ],
    ];
    $closure = $this->access->filterClosure(
      $this->graphTraversal->dependencyClosure($roots, (int) $form_state->getValue('max_depth')),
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
    ];

    $form_state->set('content_graph_preview', $preview);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Builds the preview render array.
   *
   * @param array $preview
   *   The export preview payload.
   *
   * @return array
   *   The preview render array.
   */
  private function buildPreview(array $preview): array {
    $graph_id = 'content-graph-preview';
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-graph-preview']],
      '#attached' => [
        'library' => ['content_graph/preview'],
        'drupalSettings' => [
          'contentGraphPreview' => [
            $graph_id => $this->visualizationData($preview),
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
          'id' => $graph_id,
          'class' => ['content-graph-preview__graph'],
          'aria-label' => $this->t('Content dependency graph'),
        ],
      ],
      'entities' => $this->buildTable(
        $this->t('Entities'),
        ['Type', 'Bundle', 'UUID', 'Revision', 'Label'],
        $this->entityRows($preview['entities']),
      ),
      'edges' => $this->buildTable(
        $this->t('Edges'),
        ['Source', 'Field', 'Kind', 'Target', 'Target revision'],
        $this->edgeRows($preview['edges']),
      ),
      'missing' => $this->buildTable(
        $this->t('Missing'),
        ['Target', 'Reason'],
        $this->missingRows($preview['missing']),
      ),
      'json' => [
        '#type' => 'details',
        '#title' => $this->t('Preview JSON'),
        '#open' => FALSE,
        // As a child rather than #value: html_tag only admin-filters its
        // #value, which still lets markup inside an entity label render.
        'value' => [
          '#type' => 'html_tag',
          '#tag' => 'pre',
          'json' => [
            '#plain_text' => json_encode($preview, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
          ],
        ],
      ],
    ];
  }

  /**
   * Builds a simple table render array.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The table title.
   * @param array $header
   *   The table headers.
   * @param array $rows
   *   The table rows.
   *
   * @return array
   *   A details-wrapped table render array.
   */
  private function buildTable($title, array $header, array $rows): array {
    return [
      '#type' => 'details',
      '#title' => $title,
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#header' => $header,
        '#rows' => $rows,
        '#empty' => $this->t('No rows.'),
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
        'drupalId' => isset($entity['drupal_id']) ? (string) $entity['drupal_id'] : NULL,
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
    // Bulk preview has no single root entity, so the JS treats every
    // resolvable node as followable. Pass NULL to skip the is-root
    // styling that the per-entity tab uses.
    return [
      'nodes' => array_values($nodes),
      'edges' => $edges,
      'root' => NULL,
    ];
  }

  /**
   * Builds the per-entity content-graph URL via Drupal's URL generator.
   *
   * See ContentGraphEntityPreviewController::graphUrlForEntity for the
   * full rationale — duplicated here because both render paths emit
   * the same JS payload shape and we want both to handle quirky
   * canonical link templates (media's /media/{media}/edit, etc.).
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

  /**
   * Converts entity summaries to table rows.
   *
   * @param array $entities
   *   Traversal entity rows.
   *
   * @return array
   *   Table rows.
   */
  private function entityRows(array $entities): array {
    return array_map(static fn (array $entity): array => [
      $entity['entity_type'],
      $entity['bundle'] ?? '',
      $entity['uuid'],
      $entity['revision_id'] ?? '',
      $entity['label'] ?? '',
    ], $entities);
  }

  /**
   * Converts edge summaries to table rows.
   *
   * @param array $edges
   *   Traversal edge rows.
   *
   * @return array
   *   Table rows.
   */
  private function edgeRows(array $edges): array {
    return array_map(static fn (array $edge): array => [
      $edge['source_entity_type'] . ':' . $edge['source_uuid'],
      $edge['field_name'],
      $edge['edge_kind'],
      $edge['target_entity_type'] . ':' . ($edge['target_uuid'] ?? $edge['target_id'] ?? 'unknown'),
      $edge['target_revision_id'] ?? '',
    ], $edges);
  }

  /**
   * Converts missing dependency summaries to table rows.
   *
   * @param array $missing
   *   Missing dependency rows.
   *
   * @return array
   *   Table rows.
   */
  private function missingRows(array $missing): array {
    return array_map(static fn (array $row): array => [
      $row['target_entity_type'] . ':' . ($row['target_uuid'] ?? $row['target_id'] ?? 'unknown'),
      $row['reason'] ?? '',
    ], $missing);
  }

  /**
   * Loads the root entity, or NULL when it is missing or not viewable.
   *
   * The two cases are deliberately indistinguishable, so the form cannot be
   * used to probe for content the viewer may not see.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $identifier
   *   The entity UUID or local ID.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The loaded entity, or NULL when none matches or it is not viewable.
   */
  private function loadViewableEntity(string $entity_type, string $identifier): ?EntityInterface {
    $entity = $this->loadEntity($entity_type, $identifier);

    return $entity !== NULL && $this->access->canViewEntity($entity, $this->currentUser()) ? $entity : NULL;
  }

  /**
   * Loads an entity by UUID, falling back to its local ID.
   *
   * @param string $entity_type
   *   The entity type ID.
   * @param string $identifier
   *   The entity UUID or local ID.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The loaded entity, or NULL when no entity matches.
   */
  private function loadEntity(string $entity_type, string $identifier): ?EntityInterface {
    $storage = $this->entityTypeManager->getStorage($entity_type);
    $entities = $storage->loadByProperties(['uuid' => $identifier]);
    if ($entity = reset($entities)) {
      return $entity;
    }
    return $storage->load($identifier);
  }

  /**
   * Builds available entity type options for preview roots.
   *
   * @return array
   *   Entity type labels keyed by entity type ID.
   */
  private function entityTypeOptions(): array {
    $options = [];
    foreach (['node', 'media', 'file', 'taxonomy_term', 'user'] as $entity_type) {
      if ($this->entityTypeManager->hasDefinition($entity_type)) {
        $definition = $this->entityTypeManager->getDefinition($entity_type);
        $options[$entity_type] = $definition->getLabel();
      }
    }
    return $options ?: ['node' => $this->t('Content')];
  }

}
