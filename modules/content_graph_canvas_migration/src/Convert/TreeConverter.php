<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Convert;

use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingInterface;
use Drupal\content_graph_canvas_migration\Mapping\CanvasMigrationMappingRegistryInterface;

/**
 * Walks a Cohesion `canvas` tree depth-first and emits a flat list
 * of Canvas `component_tree` items.
 *
 * Translates Cohesion's two structural concepts:
 *
 * 1. **Component instances** (nodes with `componentId`) — become
 *    Canvas component_tree items. The instance uuid is carried 1:1.
 *    Mapping registry resolves source componentId → target Canvas
 *    component_id. InstanceConverter (Phase 2) translates the
 *    instance's `model[<instance_uuid>]` data into Canvas inputs.
 *
 * 2. **Dropzones** (nodes with `type=dropzone` or no componentId
 *    but containing children) — Cohesion's named slots inside a
 *    parent component. Dropzones don't become tree items
 *    themselves; their children become tree items with
 *    `parent_uuid` set to the parent component instance and
 *    `slot` resolved from the parent's slot_mapping
 *    (`<dropzone_uuid>: <canvas_slot_name>`).
 *
 * Multiple roots at the top level are normal — a Cohesion page
 * typically has several root component instances side-by-side.
 * Each gets `parent_uuid=NULL`.
 *
 * Unmapped instances (source componentId has no mapping registered)
 * are dropped from the output and recorded in
 * `TreeConversionResult.unmappedInstances`. The caller's
 * `--unmapped` policy decides whether to fail or proceed.
 *
 * Stateless; the only injected collaborators are the mapping
 * registry, the instance converter, and the version resolver —
 * all interfaces, so the walker is unit-testable against fixtures
 * without Drupal entity storage or Canvas being installed.
 */
final readonly class TreeConverter {

  /**
   * Builder discriminator this converter walks for.
   *
   * v1 only handles Cohesion source data. When Phase 8 generalizes
   * to multi-builder, this constant moves into a per-builder
   * walker class (CohesionTreeConverter, ParagraphsTreeConverter,
   * etc.) and the orchestrator dispatches by source_builder.
   */
  private const SOURCE_BUILDER = 'cohesion';

  public function __construct(
    private CanvasMigrationMappingRegistryInterface $registry,
    private InstanceConverter $instanceConverter,
    private ComponentVersionResolverInterface $versionResolver,
  ) {
  }

  /**
   * Converts one Cohesion `canvas + model` pair to a Canvas
   * component_tree.
   *
   * @param array<int, array<string, mixed>> $canvas
   *   Root-level canvas array from cohesion_layout's decoded
   *   json_values. List of root component instances (and
   *   possibly dropzones at root, though uncommon).
   * @param array<string, array<string, mixed>> $model
   *   Cohesion's `model` map: instance uuid → field-uuid-keyed
   *   value map. Used to populate each instance's inputs.
   */
  public function convert(array $canvas, array $model): TreeConversionResult {
    $items = [];
    $instanceResults = [];
    $unmapped = [];
    $warnings = [];

    foreach ($canvas as $node) {
      if (!is_array($node)) {
        continue;
      }
      $this->visit(
        node: $node,
        parentUuid: NULL,
        slot: NULL,
        model: $model,
        items: $items,
        instanceResults: $instanceResults,
        unmapped: $unmapped,
        warnings: $warnings,
      );
    }

    return new TreeConversionResult(
      items: $items,
      instanceResults: $instanceResults,
      unmappedInstances: $unmapped,
      warnings: $warnings,
    );
  }

  /**
   * Recursive visitor.
   *
   * @param array<string, mixed> $node
   *   The current Cohesion canvas-tree node (instance or dropzone).
   * @param string|null $parentUuid
   *   Parent component instance uuid for this node, or NULL at root.
   * @param string|null $slot
   *   Canvas slot name to assign to this node (when emitted as a
   *   tree item). NULL means root or default-slot.
   * @param array<string, array<string, mixed>> $model
   *   Cohesion's model map (passed through unchanged at every depth).
   * @param list<ComponentTreeItem> $items
   *   Accumulator for emitted tree items.
   * @param list<InstanceConversionResult> $instanceResults
   *   Accumulator for per-instance audit results.
   * @param list<array{uuid: string, component_id: string, reason: string}> $unmapped
   *   Accumulator for unmapped-instance records.
   * @param list<string> $warnings
   *   Accumulator for tree-level warnings.
   */
  private function visit(
    array $node,
    ?string $parentUuid,
    ?string $slot,
    array $model,
    array &$items,
    array &$instanceResults,
    array &$unmapped,
    array &$warnings,
  ): void {
    // Dropzone — not a tree item itself. Children inherit
    // parentUuid (the component instance the dropzone sits inside)
    // and get slot resolved via the parent's slot_mapping.
    if ($this->isDropzone($node)) {
      $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
      // Slot for THIS dropzone's children was already resolved by
      // the caller (a component-instance visit) — it's the $slot
      // arg. So we just iterate the children with the same slot.
      foreach ($children as $child) {
        if (!is_array($child)) {
          continue;
        }
        $this->visit($child, $parentUuid, $slot, $model, $items, $instanceResults, $unmapped, $warnings);
      }
      return;
    }

    // Component instance.
    $instanceUuid = (string) ($node['uuid'] ?? '');
    $sourceComponentId = (string) ($node['componentId'] ?? '');
    if ($instanceUuid === '' || $sourceComponentId === '') {
      // Malformed node — record warning, don't recurse.
      $warnings[] = sprintf(
        'Malformed canvas node: missing uuid or componentId (uuid=%s, componentId=%s)',
        $instanceUuid,
        $sourceComponentId,
      );
      return;
    }
    $mapping = $this->registry->findBySource(self::SOURCE_BUILDER, $sourceComponentId);
    if ($mapping === NULL) {
      $unmapped[] = [
        'uuid' => $instanceUuid,
        'component_id' => $sourceComponentId,
        'reason' => 'no_mapping',
      ];
      // Don't recurse — children of an unmapped instance can't be
      // placed somewhere meaningful in the target tree. They get
      // recorded too so the operator sees the full scope of what's
      // being dropped.
      $this->collectDescendantsAsUnmapped($node, $unmapped);
      return;
    }
    $modelForInstance = is_array($model[$instanceUuid] ?? NULL) ? $model[$instanceUuid] : [];
    $instanceResult = $this->instanceConverter->convert($modelForInstance, $mapping);
    $instanceResults[] = $instanceResult;

    $canvasComponentId = $mapping->getCanvasComponentId();
    $version = $this->versionResolver->getActiveVersion($canvasComponentId);
    if ($version === NULL) {
      $warnings[] = sprintf(
        'Canvas Component "%s" not found on target — emitting item with NULL version (Phase 6 verifier will catch).',
        $canvasComponentId,
      );
    }

    $items[] = new ComponentTreeItem(
      uuid: $instanceUuid,
      parentUuid: $parentUuid,
      slot: $slot,
      componentId: $canvasComponentId,
      componentVersion: $version,
      inputs: $instanceResult->inputs,
      label: isset($node['label']) && is_string($node['label']) ? $node['label'] : NULL,
    );

    // Recurse into the instance's children. Children of a
    // component instance arrive either:
    //   a) directly as components → slot = 'default'
    //   b) inside a dropzone node → slot = mapping.slot_mapping[dropzone_uuid]
    //                              or fallback to 'default' if no mapping
    $slotMapping = $mapping->getSlotMapping();
    $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
    foreach ($children as $child) {
      if (!is_array($child)) {
        continue;
      }
      if ($this->isDropzone($child)) {
        $dropzoneUuid = (string) ($child['uuid'] ?? '');
        $childSlot = $slotMapping[$dropzoneUuid] ?? NULL;
        if ($childSlot === NULL && $dropzoneUuid !== '') {
          $warnings[] = sprintf(
            'Dropzone %s under instance %s has no slot_mapping entry — falling back to "default".',
            $dropzoneUuid,
            $instanceUuid,
          );
          $childSlot = 'default';
        }
        $this->visit($child, $instanceUuid, $childSlot, $model, $items, $instanceResults, $unmapped, $warnings);
      }
      else {
        // Direct child instance — default slot.
        $this->visit($child, $instanceUuid, 'default', $model, $items, $instanceResults, $unmapped, $warnings);
      }
    }
  }

  /**
   * Detects whether a node is a dropzone vs a component instance.
   *
   * Cohesion's tree mixes both shapes. The `type` discriminator is
   * the cleanest signal when present; we fall back to a heuristic
   * (no componentId AND has children) for older formats that don't
   * carry the discriminator.
   *
   * @param array<string, mixed> $node
   */
  private function isDropzone(array $node): bool {
    if (isset($node['type']) && is_string($node['type']) && strtolower($node['type']) === 'dropzone') {
      return TRUE;
    }
    return !isset($node['componentId']) && isset($node['children']) && is_array($node['children']);
  }

  /**
   * Collects every component instance uuid under an unmapped node
   * so the operator sees the full scope of what gets dropped.
   *
   * @param array<string, mixed> $node
   * @param list<array{uuid: string, component_id: string, reason: string}> $unmapped
   */
  private function collectDescendantsAsUnmapped(array $node, array &$unmapped): void {
    $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
    foreach ($children as $child) {
      if (!is_array($child)) {
        continue;
      }
      if (isset($child['uuid'], $child['componentId'])
        && is_string($child['uuid'])
        && is_string($child['componentId'])
      ) {
        $unmapped[] = [
          'uuid' => $child['uuid'],
          'component_id' => $child['componentId'],
          'reason' => 'descendant_of_unmapped',
        ];
      }
      $this->collectDescendantsAsUnmapped($child, $unmapped);
    }
  }

}
