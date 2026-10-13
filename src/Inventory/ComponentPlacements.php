<?php

declare(strict_types=1);

namespace Drupal\content_graph\Inventory;

/**
 * Reads component placements out of page-builder data by its structure.
 *
 * The inventory used to find placements with regular expressions over
 * the serialized JSON. That counted the key wherever it appeared, such as
 * Site Studio's model and mapper or any structured field of a Canvas
 * document, and silently dropped IDs the pattern did not anticipate.
 * These read the structure each builder actually stores, so only real
 * placements count.
 */
final class ComponentPlacements {

  /**
   * Field type Canvas stores its component trees in.
   */
  public const CANVAS_TREE_FIELD_TYPE = 'component_tree';

  /**
   * Lists the component IDs placed in a Site Studio json_values blob.
   *
   * Placements live in the `canvas` tree, where each node that is a
   * component carries its `componentId` and nests further elements in
   * `children`. The model, mapper and element settings are not placements
   * and are not read.
   *
   * @param string $jsonValues
   *   The raw json_values string.
   *
   * @return list<string>
   *   One entry per placement, so a component placed twice appears twice.
   *   Empty for a value that is not valid JSON.
   */
  public static function fromSiteStudioJsonValues(string $jsonValues): array {
    $decoded = json_decode($jsonValues, TRUE);
    if (!is_array($decoded) || !is_array($decoded['canvas'] ?? NULL)) {
      return [];
    }

    $ids = [];
    self::walkSiteStudioCanvas($decoded['canvas'], $ids);

    return $ids;
  }

  /**
   * Lists the components placed in a stored document's Canvas trees.
   *
   * Any field of the component tree type counts, on any entity type, not
   * just canvas_page. Each item of the tree is one placement.
   *
   * @param array<string, mixed> $document
   *   A decoded content_graph_entity document.
   *
   * @return list<array{component_id: string, component_version: string}>
   *   One entry per placement. The version is empty when the item has none.
   */
  public static function fromCanvasDocument(array $document): array {
    $placements = [];
    foreach ($document['fields'] ?? [] as $field) {
      if (!is_array($field) || ($field['type'] ?? NULL) !== self::CANVAS_TREE_FIELD_TYPE || !is_array($field['values'] ?? NULL)) {
        continue;
      }

      foreach ($field['values'] as $item) {
        $id = is_array($item) ? ($item['component_id'] ?? NULL) : NULL;
        if (!is_string($id) || $id === '') {
          continue;
        }

        $version = $item['component_version'] ?? '';
        $placements[] = [
          'component_id' => $id,
          'component_version' => is_string($version) ? $version : '',
        ];
      }
    }

    return $placements;
  }

  /**
   * Collects componentIds from canvas nodes, descending into children.
   *
   * @param array<mixed> $nodes
   *   Canvas nodes at one depth.
   * @param list<string> $ids
   *   The collected IDs, appended to.
   */
  private static function walkSiteStudioCanvas(array $nodes, array &$ids): void {
    foreach ($nodes as $node) {
      if (!is_array($node)) {
        continue;
      }

      $id = $node['componentId'] ?? NULL;
      if (is_string($id) && $id !== '') {
        $ids[] = $id;
      }

      if (is_array($node['children'] ?? NULL)) {
        self::walkSiteStudioCanvas($node['children'], $ids);
      }
    }
  }

}
