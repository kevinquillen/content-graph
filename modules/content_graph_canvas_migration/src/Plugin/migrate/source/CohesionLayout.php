<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Plugin\migrate\source;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\migrate\Attribute\MigrateSource;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Plugin\migrate\source\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Yields one row per cohesion_layout entity.
 *
 * Each row carries the raw `json_values` JSON (canvas + model) so
 * the `cohesion_canvas_tree` process plugin can decode + convert
 * it into the Canvas component_tree field shape.
 *
 * The row's primary key is the cohesion_layout id; Migrate's
 * `migrate_map_cohesion_to_canvas` table will track each
 * cohesion_layout's mapping to the resulting canvas_page so
 * re-runs are idempotent and `migrate:rollback` cleans up cleanly.
 *
 * Filtering: optional `bundles` plugin configuration narrows to a
 * subset of host bundles (not yet implemented; v1 yields all
 * cohesion_layout entities).
 */
#[MigrateSource(id: 'cohesion_layout')]
final class CohesionLayout extends SourcePluginBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    MigrationInterface $migration,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $migration);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition, ?MigrationInterface $migration = NULL): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $migration,
      $container->get('entity_type.manager'),
    );
  }

  public function __toString(): string {
    return 'cohesion_layout entities';
  }

  public function fields(): array {
    return [
      'id' => 'Cohesion layout entity ID',
      'uuid' => 'Cohesion layout UUID',
      'json_values' => 'Raw JSON containing canvas[] and model{}',
      'langcode' => 'Language code',
    ];
  }

  public function getIds(): array {
    return [
      'id' => [
        'type' => 'integer',
        'alias' => 'cl',
      ],
    ];
  }

  protected function initializeIterator(): \Iterator {
    if (!$this->entityTypeManager->hasDefinition('cohesion_layout')) {
      return new \ArrayIterator([]);
    }
    $storage = $this->entityTypeManager->getStorage('cohesion_layout');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->execute();

    return (function () use ($storage, $ids): \Generator {
      foreach ($ids as $id) {
        $layout = $storage->load($id);
        if ($layout === NULL) {
          continue;
        }
        $jsonValues = (string) ($layout->get('json_values')->value ?? '');
        yield [
          'id' => (int) $layout->id(),
          'uuid' => (string) $layout->uuid(),
          'json_values' => $jsonValues,
          'langcode' => $layout->language()->getId(),
        ];
      }
    })();
  }

  public function count($refresh = FALSE): int {
    if (!$this->entityTypeManager->hasDefinition('cohesion_layout')) {
      return 0;
    }
    return (int) $this->entityTypeManager
      ->getStorage('cohesion_layout')
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

}
