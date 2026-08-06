<?php

declare(strict_types=1);

namespace Drupal\content_graph\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Exposes the import run log to Views.
 *
 * The log records every entity an import wrote to this site, which is the
 * closest thing the module has to an audit trail: what arrived, from which
 * package, applied by whom, and what the planner decided about each item.
 * Until now the only ways to read it were SQL and the job admin controller,
 * neither of which a site builder can filter or hand to an editor.
 *
 * A base table rather than an entity type, so relationships to the content
 * it references are not automatic. `entity_type` plus `uuid` identify the
 * row's subject; joining to the entity itself would need a per-type
 * relationship, which is deliberately left out rather than guessed at.
 */
final class ContentGraphViewsHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_views_data().
   */
  #[Hook('views_data')]
  public function viewsData(): array {
    $data['content_graph_entity']['table']['group'] = $this->t('Content Graph');
    $data['content_graph_entity']['table']['base'] = [
      'field' => 'id',
      'title' => $this->t('Content Graph indexed entities'),
      'help' => $this->t('The unified content graph projection across entity types and bundles, including hard-delete and Trash state.'),
    ];

    $data['content_graph_entity']['id'] = [
      'title' => $this->t('Projection ID'),
      'help' => $this->t('Primary key of the indexed row.'),
      'field' => ['id' => 'numeric'],
      'filter' => ['id' => 'numeric'],
      'sort' => ['id' => 'standard'],
      'argument' => ['id' => 'numeric'],
    ];

    $projectionStrings = [
      'entity_type' => [$this->t('Entity type'), $this->t('Drupal entity type ID, for example node or media.')],
      'bundle' => [$this->t('Bundle'), $this->t('Entity bundle or subtype.')],
      'uuid' => [$this->t('Entity UUID'), $this->t('Portable entity identifier used by content_graph promotion.')],
      'drupal_id' => [$this->t('Drupal ID'), $this->t('Local entity ID on this site.')],
      'langcode' => [$this->t('Language code'), $this->t('Language code of the indexed entity.')],
      'label' => [$this->t('Label'), $this->t('Entity label recorded in the projection.')],
      'content_hash' => [$this->t('Content hash'), $this->t('Canonical content hash used for promotion comparisons.')],
    ];
    foreach ($projectionStrings as $column => [$title, $help]) {
      $data['content_graph_entity'][$column] = [
        'title' => $title,
        'help' => $help,
        'field' => ['id' => 'standard'],
        'filter' => ['id' => 'string'],
        'sort' => ['id' => 'standard'],
        'argument' => ['id' => 'string'],
      ];
    }

    $projectionBooleans = [
      'status' => [
        $this->t('Published status'),
        $this->t('Published status when the entity type supplies one.'),
      ],
      'deleted' => [
        $this->t('Hard deleted'),
        $this->t('The entity no longer exists and this projection row is a tombstone.'),
      ],
      'trashed' => [
        $this->t('Trashed'),
        $this->t('The entity still exists but is currently in Trash.'),
      ],
    ];

    foreach ($projectionBooleans as $column => [$title, $help]) {
      $data['content_graph_entity'][$column] = [
        'title' => $title,
        'help' => $help,
        'field' => ['id' => 'boolean'],
        'filter' => ['id' => 'boolean'],
        'sort' => ['id' => 'standard'],
      ];
    }

    $projectionDates = [
      'changed' => [
        $this->t('Entity changed'),
        $this->t('The entity-provided changed timestamp, when available.'),
      ],
      'created_at' => [
        $this->t('Indexed initially'),
        $this->t('When this projection row was first created.'),
      ],
      'updated_at' => [
        $this->t('Indexed most recently'),
        $this->t('When this projection row was most recently refreshed.'),
      ],
    ];

    foreach ($projectionDates as $column => [$title, $help]) {
      $data['content_graph_entity'][$column] = [
        'title' => $title,
        'help' => $help,
        'field' => ['id' => 'date'],
        'filter' => ['id' => 'date'],
        'sort' => ['id' => 'date'],
        'argument' => ['id' => 'date'],
      ];
    }

    $data['content_graph_import_log']['table']['group'] = $this->t('Content Graph');
    $data['content_graph_import_log']['table']['base'] = [
      'field' => 'id',
      'title' => $this->t('Content Graph import log'),
      'help' => $this->t('One row per entity written by an import, with the decision the planner made about it.'),
    ];

    $data['content_graph_import_log']['id'] = [
      'title' => $this->t('Log ID'),
      'help' => $this->t('Primary key of the log row.'),
      'field' => ['id' => 'numeric'],
      'filter' => ['id' => 'numeric'],
      'sort' => ['id' => 'standard'],
      'argument' => ['id' => 'numeric'],
    ];

    $data['content_graph_import_log']['entity_type'] = [
      'title' => $this->t('Entity type'),
      'help' => $this->t('Entity type ID the row refers to, for example node or block_content.'),
      'field' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'sort' => ['id' => 'standard'],
      'argument' => ['id' => 'string'],
    ];

    $data['content_graph_import_log']['uuid'] = [
      'title' => $this->t('Entity UUID'),
      'help' => $this->t('UUID of the entity that was written. Stable across sites, unlike its local ID.'),
      'field' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'sort' => ['id' => 'standard'],
      'argument' => ['id' => 'string'],
    ];

    $data['content_graph_import_log']['status'] = [
      'title' => $this->t('Plan status'),
      'help' => $this->t('What the planner decided: create, create_revision, skip_identical, conflict, and so on.'),
      'field' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'sort' => ['id' => 'standard'],
      'argument' => ['id' => 'string'],
    ];

    $data['content_graph_import_log']['package_uuid'] = [
      'title' => $this->t('Package UUID'),
      'help' => $this->t('The promotion package this row came from. Groups every entity applied by one push.'),
      'field' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'sort' => ['id' => 'standard'],
      'argument' => ['id' => 'string'],
    ];

    $data['content_graph_import_log']['operator_uuid'] = [
      'title' => $this->t('Operator UUID'),
      'help' => $this->t('UUID of the account credited with the push on the sending site.'),
      'field' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'sort' => ['id' => 'standard'],
    ];

    $data['content_graph_import_log']['imported_hash'] = [
      'title' => $this->t('Imported content hash'),
      'help' => $this->t('The content hash that was applied. It differing from the entity’s current hash is how a later import detects that this site was edited since.'),
      'field' => ['id' => 'standard'],
      'filter' => ['id' => 'string'],
      'sort' => ['id' => 'standard'],
    ];

    $data['content_graph_import_log']['imported_at'] = [
      'title' => $this->t('Imported'),
      'help' => $this->t('When the row was written.'),
      'field' => ['id' => 'date'],
      'filter' => ['id' => 'date'],
      'sort' => ['id' => 'date'],
      'argument' => ['id' => 'date'],
    ];

    return $data;
  }

}
