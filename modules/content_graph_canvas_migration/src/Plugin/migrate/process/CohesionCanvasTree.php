<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Plugin\migrate\process;

use Drupal\content_graph_canvas_migration\Convert\TreeConverter;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Converts Cohesion `json_values` JSON into a Canvas component_tree
 * field value (an array of deltas).
 *
 * Bridges the existing TreeConverter into Migrate's process pipeline.
 * The plugin owns nothing — it decodes, dispatches to TreeConverter,
 * and maps each result item to the array shape Canvas's
 * `ComponentTreeItem` field expects.
 *
 * Returns multiple values: each tree item becomes one delta on the
 * destination field. Migrate's destination plugin then calls
 * `$entity->set('components', $deltas)`, which Drupal's FieldItemList
 * understands natively.
 *
 * Configuration: none. Source must be the raw json_values string.
 */
#[MigrateProcess(id: 'cohesion_canvas_tree', handle_multiples: TRUE)]
final class CohesionCanvasTree extends ProcessPluginBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    private readonly TreeConverter $treeConverter,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('content_graph_canvas_migration.tree_converter'),
    );
  }

  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): array {
    if (!is_string($value) || $value === '') {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    if (!is_array($decoded)) {
      return [];
    }

    $canvas = is_array($decoded['canvas'] ?? NULL) ? $decoded['canvas'] : [];
    $model = is_array($decoded['model'] ?? NULL) ? $decoded['model'] : [];

    $result = $this->treeConverter->convert($canvas, $model);

    return array_map(
      static fn ($item): array => $item->toFieldItem(),
      $result->items,
    );
  }

  public function multiple(): bool {
    return TRUE;
  }

}
