<?php

declare(strict_types=1);

namespace Drupal\content_graph_layout_builder\Rehydrator;

use Drupal\content_graph\Import\EntityMatcherInterface;
use Drupal\content_graph\Import\FieldRehydratorInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;

/**
 * Rehydrates packaged layout_section field payloads into Section objects.
 *
 * Drupal's layout_section field setter takes a list of
 * ['section' => SectionObject] tuples. The package format ships a
 * pure-JSON form of the same data (sections with layout_id /
 * layout_settings / components, components with uuid / plugin_id /
 * region / weight / configuration with block_uuid). This class
 * bridges the two.
 *
 * Per-plugin-family rules:
 *
 *   inline_block:{bundle}
 *     Configuration has block_uuid; resolve to the local block_content
 *     entity via the EntityMatcher, set block_id + block_revision_id,
 *     remove block_uuid. Drop the component on a resolution failure
 *     because Drupal will render a missing region for a dangling
 *     block_id.
 *
 *   block_content:{uuid}
 *     The plugin id itself carries the portable UUID; Drupal resolves
 *     at render. Pass through.
 *
 *   field_block:{type}:{bundle}:{field}
 *     References the host entity's field; nothing to resolve. Pass
 *     through.
 *
 *   views_block:{view_id}-{display_id}
 *     References a View, which is config. Assumed to exist on target
 *     (StructuralPreflight does not yet enforce this; future work).
 *
 *   Anything else
 *     Drop the component, emit a warning naming the plugin id.
 */
final readonly class LayoutSectionRehydrator implements FieldRehydratorInterface {

  /**
   * Configuration keys reserved by the inline_block plugin for local IDs.
   *
   * Stripped from input + replaced with resolved values; block_uuid is
   * the portable carrier that the rehydrator translates.
   */
  private const LOCAL_BLOCK_CONFIG_KEYS = [
    'block_id',
    'block_revision_id',
    'block_serialized',
  ];

  public function __construct(
    private EntityMatcherInterface $matcher,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function supportsFieldType(string $fieldType): bool {
    return $fieldType === 'layout_section' && class_exists(Section::class);
  }

  /**
   * {@inheritdoc}
   */
  public function rehydrate(string $fieldName, array $packagedValues): array {
    $warnings = [];
    $items = [];
    foreach ($packagedValues as $sectionIndex => $sectionPayload) {
      if (!is_array($sectionPayload)) {
        $warnings[] = sprintf('Section at index %d is not an array; skipped.', $sectionIndex);
        continue;
      }
      $section = $this->rehydrateSection($sectionPayload, $sectionIndex, $warnings);
      if ($section === NULL) {
        continue;
      }
      $items[] = ['section' => $section];
    }
    return [
      'values' => $items,
      'warnings' => $warnings,
    ];
  }

  /**
   * Rehydrates one Section. Returns NULL when the payload is malformed.
   *
   * @param array<string, mixed> $payload
   *   The portable section payload to rehydrate.
   * @param int $sectionIndex
   *   The zero-based index of the section within the field value list.
   * @param list<string> $warnings
   *   Collected warning messages, appended to by reference.
   *
   * @return \Drupal\layout_builder\Section|null
   *   The rehydrated section, or NULL when the payload is malformed.
   */
  private function rehydrateSection(array $payload, int $sectionIndex, array &$warnings): ?Section {
    $layoutId = $payload['layout_id'] ?? NULL;
    if (!is_string($layoutId) || $layoutId === '') {
      $warnings[] = sprintf('Section at index %d missing layout_id; skipped.', $sectionIndex);
      return NULL;
    }
    $layoutSettings = is_array($payload['layout_settings'] ?? NULL)
      ? $payload['layout_settings']
      : [];

    $components = [];
    foreach ($payload['components'] ?? [] as $componentPayload) {
      if (!is_array($componentPayload)) {
        continue;
      }
      $component = $this->rehydrateComponent($componentPayload, $warnings);
      if ($component === NULL) {
        continue;
      }
      $components[$component->getUuid()] = $component;
    }

    return new Section($layoutId, $layoutSettings, $components);
  }

  /**
   * Rehydrates one SectionComponent.
   *
   * Returns NULL when the payload is malformed or its block reference fails
   * to resolve.
   *
   * @param array<string, mixed> $payload
   *   The portable component payload to rehydrate.
   * @param list<string> $warnings
   *   Collected warning messages, appended to by reference.
   *
   * @return \Drupal\layout_builder\SectionComponent|null
   *   The rehydrated component, or NULL when it is dropped.
   */
  private function rehydrateComponent(array $payload, array &$warnings): ?SectionComponent {
    $uuid = (string) ($payload['uuid'] ?? '');
    $region = (string) ($payload['region'] ?? '');
    $pluginId = (string) ($payload['plugin_id'] ?? '');
    if ($uuid === '' || $region === '' || $pluginId === '') {
      $warnings[] = sprintf('Component missing uuid/region/plugin_id; skipped (plugin_id=%s, uuid=%s).', $pluginId ?: '(none)', $uuid ?: '(none)');
      return NULL;
    }

    $configuration = is_array($payload['configuration'] ?? NULL) ? $payload['configuration'] : [];
    $resolved = $this->resolveConfiguration($pluginId, $configuration, $uuid, $warnings);
    if ($resolved === NULL) {
      return NULL;
    }

    $component = new SectionComponent($uuid, $region, $resolved);
    if (isset($payload['weight'])) {
      $component->setWeight((int) $payload['weight']);
    }
    return $component;
  }

  /**
   * Translates portable component configuration to the runtime shape.
   *
   * Returns NULL when the component should be dropped (e.g. inline block
   * uuid that does not resolve, unknown plugin family).
   *
   * @param string $pluginId
   *   The component plugin id.
   * @param array<string, mixed> $configuration
   *   The portable component configuration.
   * @param string $componentUuid
   *   The component UUID, used in warning messages.
   * @param list<string> $warnings
   *   Collected warning messages, appended to by reference.
   *
   * @return array<string, mixed>|null
   *   The runtime configuration, or NULL when the component is dropped.
   */
  private function resolveConfiguration(string $pluginId, array $configuration, string $componentUuid, array &$warnings): ?array {
    [$family] = $this->splitPluginId($pluginId);

    if ($family === 'inline_block') {
      $blockUuid = $configuration['block_uuid'] ?? NULL;
      if (!is_string($blockUuid) || $blockUuid === '') {
        $warnings[] = sprintf('Inline block component %s missing block_uuid; dropped.', $componentUuid);
        return NULL;
      }
      $block = $this->matcher->match('block_content', $blockUuid);
      if (!$block instanceof EntityInterface) {
        $warnings[] = sprintf('Inline block component %s references block_uuid %s which is not on the target; dropped.', $componentUuid, $blockUuid);
        return NULL;
      }
      foreach (self::LOCAL_BLOCK_CONFIG_KEYS as $key) {
        unset($configuration[$key]);
      }
      unset($configuration['block_uuid']);
      $configuration['block_id'] = (int) $block->id();
      if (method_exists($block, 'getRevisionId') && $block->getRevisionId() !== NULL) {
        $configuration['block_revision_id'] = (int) $block->getRevisionId();
      }
      return $configuration;
    }

    $passthroughFamilies = [
      'block_content',
      'field_block',
      'views_block',
      'system_branding_block',
      'system_menu_block',
      'broken',
    ];
    if (in_array($family, $passthroughFamilies, TRUE)) {
      // Reusable block_content, field blocks, views blocks, and stock
      // core blocks need no translation — their plugin id carries
      // everything Drupal needs, and the configuration is portable.
      return $configuration;
    }

    // Unknown plugin family. Pass through with a warning instead of
    // hard-dropping: many contrib block plugins are simple enough that
    // their config travels untouched, and dropping silently breaks
    // operator expectations more often than the alternative.
    $warnings[] = sprintf('Unknown plugin family "%s" on component %s; passing configuration through unchanged.', $family, $componentUuid);
    return $configuration;
  }

  /**
   * Splits a plugin id on the first colon.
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

}
