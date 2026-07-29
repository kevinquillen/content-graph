<?php

declare(strict_types=1);

namespace Drupal\content_graph_layout_builder\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Plugin\ContentGraphProvider\DefaultEntityProvider;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;

/**
 * Adds Layout Builder awareness to the content graph.
 *
 * The DefaultEntityProvider walks `entity_reference`, `link`, `file`
 * and `image` fields but knows nothing about the `layout_section`
 * field type that Layout Builder uses. Without this provider:
 *
 *   - Inline blocks owned by a host entity's layout never get
 *     indexed, never travel inside a promotion package, and never
 *     resolve on the target site after an apply.
 *   - Reusable block_content references (`block_content:UUID`
 *     plugins) silently vanish from the closure.
 *   - The host entity's content_hash does not change when an
 *     editor rearranges sections or swaps a component, so the
 *     planner emits skip_identical for layouts that have actually
 *     diverged.
 *
 * The provider extends DefaultEntityProvider so standard reference
 * field walking continues to work; layout-specific edges and hash
 * inputs are added on top.
 */
#[ContentGraphProvider(
  id: 'layout_builder',
  label: new TranslatableMarkup('Layout Builder provider'),
  // Beats user/media/file (priority 20) so any entity with a layout
  // field is routed here, regardless of which other type-specific
  // provider would otherwise claim it.
  priority: 50,
)]
final class LayoutBuilderProvider extends DefaultEntityProvider {

  /**
   * Field type id Layout Builder uses for section storage.
   */
  private const LAYOUT_SECTION_FIELD_TYPE = 'layout_section';

  /**
   * Component configuration keys that carry local IDs only.
   *
   * Stripped from the portable payload because they do not transfer
   * between sites. block_uuid is added separately so the importer can
   * resolve to a local block_id at apply time.
   */
  private const LOCAL_BLOCK_CONFIG_KEYS = [
    'block_id',
    'block_revision_id',
    'block_serialized',
  ];

  /**
   * {@inheritdoc}
   */
  public function supports(EntityInterface $entity): bool {
    if (!$entity instanceof ContentEntityInterface) {
      return FALSE;
    }
    foreach ($entity->getFieldDefinitions() as $definition) {
      if ($definition->getType() === self::LAYOUT_SECTION_FIELD_TYPE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function discoverEdges(EntityInterface $entity): array {
    $edges = parent::discoverEdges($entity);
    if (!$entity instanceof ContentEntityInterface) {
      return $edges;
    }
    $sourceRevisionId = method_exists($entity, 'getRevisionId') ? $entity->getRevisionId() : NULL;
    $delta = 0;
    foreach ($this->layoutFields($entity) as $fieldName => $sections) {
      foreach ($sections as $section) {
        foreach ($section->getComponents() as $component) {
          $edge = $this->edgeForComponent(
            entity: $entity,
            fieldName: $fieldName,
            component: $component,
            delta: $delta++,
            sourceRevisionId: $sourceRevisionId,
          );
          if ($edge !== NULL) {
            $edges[] = $edge;
          }
        }
      }
    }
    return $edges;
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(EntityInterface $entity): array {
    $base = parent::normalize($entity);
    if (!$entity instanceof ContentEntityInterface) {
      return $base;
    }
    $layoutPayload = [];
    foreach ($this->layoutFields($entity) as $fieldName => $sections) {
      $sectionPayloads = [];
      foreach ($sections as $section) {
        $sectionPayloads[] = $this->normalizeSection($section);
      }
      $layoutPayload[$fieldName] = $sectionPayloads;
    }
    if ($layoutPayload !== []) {
      $base['layout'] = $layoutPayload;
    }
    return $base;
  }

  /**
   * {@inheritdoc}
   */
  public function serializeForPackage(EntityInterface $entity): array {
    $payload = parent::serializeForPackage($entity);
    if ($payload === [] || !$entity instanceof ContentEntityInterface) {
      return $payload;
    }
    foreach ($this->layoutFields($entity) as $fieldName => $sections) {
      $payload['fields'][$fieldName] = [
        'type' => self::LAYOUT_SECTION_FIELD_TYPE,
        'values' => array_map(fn (Section $s): array => $this->portableSection($s), $sections),
      ];
    }
    return $payload;
  }

  /**
   * Yields `[$field_name => Section[]]` for every layout_section field.
   *
   * @return array<string, list<\Drupal\layout_builder\Section>>
   *   Sections keyed by the layout_section field name they were read from.
   */
  private function layoutFields(ContentEntityInterface $entity): array {
    $out = [];
    foreach ($entity->getFieldDefinitions() as $fieldName => $definition) {
      if ($definition->getType() !== self::LAYOUT_SECTION_FIELD_TYPE) {
        continue;
      }
      if (!$entity->hasField($fieldName)) {
        continue;
      }
      $sections = [];
      foreach ($entity->get($fieldName) as $item) {
        $value = $item->getValue();
        if (isset($value['section']) && $value['section'] instanceof Section) {
          $sections[] = $value['section'];
        }
      }
      if ($sections !== []) {
        $out[$fieldName] = $sections;
      }
    }
    return $out;
  }

  /**
   * Resolves the edge a layout component produces, or NULL when there is none.
   *
   * Component plugin IDs the provider recognizes:
   *
   *   inline_block:{bundle}      block_content owned by this layout, located
   *                              via configuration.block_id. Edge target is
   *                              the block_content entity UUID.
   *   block_content:{uuid}       reusable block referenced by UUID. Edge
   *                              target is that UUID directly.
   *
   * Everything else (field_block, views_block, system_block, custom plugins)
   * returns NULL — those are either part of the host entity or config-owned
   * and outside the content graph's scope.
   *
   * @return array<string, mixed>|null
   *   The edge row for the indexer, or NULL when the component owns no edge.
   */
  private function edgeForComponent(
    ContentEntityInterface $entity,
    string $fieldName,
    SectionComponent $component,
    int $delta,
    int|string|null $sourceRevisionId,
  ): ?array {
    $pluginId = (string) $component->getPluginId();
    $configuration = $component->get('configuration');
    [$type, $rest] = $this->splitPluginId($pluginId);

    if ($type === 'inline_block') {
      $blockId = $configuration['block_id'] ?? NULL;
      if ($blockId === NULL) {
        return NULL;
      }
      $block = $this->entityTypeManager->getStorage('block_content')->load($blockId);
      if (!$block instanceof EntityInterface) {
        return NULL;
      }
      return $this->buildEdge(
        entity: $entity,
        fieldName: $fieldName,
        delta: $delta,
        targetEntityType: 'block_content',
        target: $block,
        sourceRevisionId: $sourceRevisionId,
        edgeKind: 'layout_inline_block',
      );
    }

    if ($type === 'block_content') {
      // Drupal core has historically supported both `block_content:UUID`
      // (newer) and `block_content:ID` (older) forms; UUID is the
      // portable one, ID would need translation. Treat $rest as a UUID
      // unless it is purely numeric.
      $blockUuid = NULL;
      $block = NULL;
      if (preg_match('/^[0-9a-f-]{36}$/i', $rest) === 1) {
        $blockUuid = $rest;
        $matches = $this->entityTypeManager->getStorage('block_content')->loadByProperties(['uuid' => $blockUuid]);
        $block = reset($matches) ?: NULL;
      }
      elseif (ctype_digit($rest)) {
        $block = $this->entityTypeManager->getStorage('block_content')->load($rest);
        $blockUuid = $block instanceof EntityInterface ? (string) $block->uuid() : NULL;
      }
      if ($blockUuid === NULL) {
        return NULL;
      }
      return $this->buildEdge(
        entity: $entity,
        fieldName: $fieldName,
        delta: $delta,
        targetEntityType: 'block_content',
        target: $block instanceof EntityInterface ? $block : NULL,
        targetUuidOverride: $blockUuid,
        sourceRevisionId: $sourceRevisionId,
        edgeKind: 'layout_block_content',
      );
    }

    return NULL;
  }

  /**
   * Splits a plugin id on the first colon.
   *
   * The block_content: form with UUIDs may contain dashes but no further
   * colons, so a simple two-part split works.
   *
   * @return array{0: string, 1: string}
   *   The plugin type and the remainder following the first colon.
   */
  private function splitPluginId(string $pluginId): array {
    $idx = strpos($pluginId, ':');
    if ($idx === FALSE) {
      return [$pluginId, ''];
    }
    return [substr($pluginId, 0, $idx), substr($pluginId, $idx + 1)];
  }

  /**
   * Composes the edge row in the shape the indexer expects.
   *
   * @return array<string, mixed>
   *   The edge row describing the source, target and edge metadata.
   */
  private function buildEdge(
    ContentEntityInterface $entity,
    string $fieldName,
    int $delta,
    string $targetEntityType,
    ?EntityInterface $target,
    int|string|null $sourceRevisionId,
    string $edgeKind,
    ?string $targetUuidOverride = NULL,
  ): array {
    return [
      'source_entity_type' => $entity->getEntityTypeId(),
      'source_uuid' => (string) $entity->uuid(),
      'source_revision_id' => $sourceRevisionId !== NULL ? (string) $sourceRevisionId : NULL,
      'source_langcode' => $entity->language()->getId(),
      'field_name' => $fieldName,
      'field_type' => self::LAYOUT_SECTION_FIELD_TYPE,
      'delta' => $delta,
      'target_entity_type' => $targetEntityType,
      'target_uuid' => $targetUuidOverride ?? ($target?->uuid()),
      'target_id' => $target !== NULL ? (string) $target->id() : '',
      'target_revision_id' => $target !== NULL && method_exists($target, 'getRevisionId') && $target->getRevisionId() !== NULL
        ? (string) $target->getRevisionId()
        : NULL,
      'edge_kind' => $edgeKind,
      'required' => 0,
    ];
  }

  /**
   * Reduces a Section to a deterministic hash input.
   *
   * @return array<string, mixed>
   *   The section reduced to layout id, settings and sorted components.
   */
  private function normalizeSection(Section $section): array {
    $components = [];
    foreach ($section->getComponents() as $uuid => $component) {
      $components[$uuid] = [
        'plugin_id' => $component->getPluginId(),
        'region' => $component->getRegion(),
        'weight' => $component->getWeight(),
        'configuration' => $this->stripLocalBlockIds($component->get('configuration') ?? []),
      ];
    }
    ksort($components);
    return [
      'layout_id' => $section->getLayoutId(),
      'layout_settings' => $section->getLayoutSettings(),
      'components' => $components,
    ];
  }

  /**
   * Builds the portable Section payload destined for a promotion package.
   *
   * @return array<string, mixed>
   *   The section as layout id, settings and portable component payloads.
   */
  private function portableSection(Section $section): array {
    $components = [];
    foreach ($section->getComponents() as $uuid => $component) {
      $components[] = [
        'uuid' => $uuid,
        'plugin_id' => $component->getPluginId(),
        'region' => $component->getRegion(),
        'weight' => $component->getWeight(),
        'configuration' => $this->portableComponentConfiguration($component),
      ];
    }
    return [
      'layout_id' => $section->getLayoutId(),
      'layout_settings' => $section->getLayoutSettings(),
      'components' => $components,
    ];
  }

  /**
   * Cleans component configuration for portability.
   *
   * Strips local block_id / block_revision_id / block_serialized and adds
   * block_uuid when the component points at an inline block content
   * entity. Reusable block_content components already carry the UUID in
   * their plugin id and need no rewrite.
   *
   * @return array<string, mixed>
   *   The configuration with local block IDs stripped and block_uuid added.
   */
  private function portableComponentConfiguration(SectionComponent $component): array {
    $configuration = $component->get('configuration') ?? [];
    $pluginId = (string) $component->getPluginId();
    [$type] = $this->splitPluginId($pluginId);
    if ($type === 'inline_block' && isset($configuration['block_id'])) {
      $block = $this->entityTypeManager->getStorage('block_content')->load($configuration['block_id']);
      if ($block instanceof EntityInterface) {
        $configuration['block_uuid'] = (string) $block->uuid();
      }
    }
    return $this->stripLocalBlockIds($configuration);
  }

  /**
   * Removes local-only block identifier keys from component configuration.
   *
   * @param array<string, mixed> $configuration
   *   The component configuration to clean.
   *
   * @return array<string, mixed>
   *   The configuration without the local block identifier keys.
   */
  private function stripLocalBlockIds(array $configuration): array {
    foreach (self::LOCAL_BLOCK_CONFIG_KEYS as $key) {
      unset($configuration[$key]);
    }
    return $configuration;
  }

}
