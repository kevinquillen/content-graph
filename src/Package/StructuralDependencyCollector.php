<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;

/**
 * Builds the `requires` block from a set of entities going into a package.
 *
 * The block lists every (entity_type, bundle) tuple, every (entity_type,
 * bundle, field, field_type) tuple, and every module that provides one of
 * those surfaces. The importer's preflight checks each against the target
 * site and refuses imports whose target is missing any of them.
 *
 * Modules unrelated to the closure (devel, admin_toolbar, the active admin
 * theme) are not listed: the goal is a tight surface that matches across
 * source and target, not a snapshot of the source's enabled-modules list.
 *
 * Streaming usage:
 *
 *   $collector->reset();
 *   foreach ($entities as $entity) {
 *     $collector->addEntity($entity);
 *   }
 *   $requires = $collector->finalize();
 *
 * Memory is bounded by the source site's schema (bundles × fields), not by
 * the number of entities passed in. Even 100k entities of one bundle
 * accumulate only one bundle row and ~N fields, where N is the bundle's
 * field count.
 */
final class StructuralDependencyCollector implements StructuralDependencyCollectorInterface {

  /**
   * Pseudo-providers reported by Drupal that are not real installable modules.
   *
   * Drupal's entity-type and field-type plugin definitions sometimes carry
   * a `provider` of `core`, which is not a module the operator can enable
   * or uninstall. Recording it in the requires block would cause every
   * import preflight to fail with a "missing_module: core" finding
   * because moduleHandler->moduleExists('core') is always FALSE.
   */
  private const PSEUDO_PROVIDERS = ['core'];

  /**
   * Accumulator: module-name => TRUE.
   *
   * @var array<string, true>
   */
  private array $modules = [];

  /**
   * Accumulator keyed by entity_type:bundle => row.
   *
   * @var array<string, array{entity_type: string, bundle: string}>
   */
  private array $bundles = [];

  /**
   * Accumulator keyed by entity_type:bundle:field => row.
   *
   * @var array<string, array{entity_type: string, bundle: string, field: string, type: string}>
   */
  private array $fields = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FieldTypePluginManagerInterface $fieldTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function collect(iterable $entities): array {
    $this->reset();
    foreach ($entities as $entity) {
      if ($entity instanceof ContentEntityInterface) {
        $this->addEntity($entity);
      }
    }
    return $this->finalize();
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->modules = [];
    $this->bundles = [];
    $this->fields = [];
  }

  /**
   * {@inheritdoc}
   */
  public function addEntity(ContentEntityInterface $entity): void {
    $entity_type_id = $entity->getEntityTypeId();
    $bundle = $entity->bundle();

    $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
    if ($definition !== NULL) {
      $provider = $definition->getProvider();
      if (!in_array($provider, self::PSEUDO_PROVIDERS, TRUE)) {
        $this->modules[$provider] = TRUE;
      }
    }

    $this->bundles[$entity_type_id . ':' . $bundle] = [
      'entity_type' => $entity_type_id,
      'bundle' => $bundle,
    ];

    foreach ($entity->getFieldDefinitions() as $field_name => $field_definition) {
      if ($field_definition->isComputed()) {
        continue;
      }
      $type = $field_definition->getType();
      $key = $entity_type_id . ':' . $bundle . ':' . $field_name;
      if (!isset($this->fields[$key])) {
        $this->fields[$key] = [
          'entity_type' => $entity_type_id,
          'bundle' => $bundle,
          'field' => $field_name,
          'type' => $type,
        ];
        $field_type_definition = $this->fieldTypeManager->getDefinition($type, FALSE);
        if ($field_type_definition !== NULL && isset($field_type_definition['provider'])) {
          $provider = (string) $field_type_definition['provider'];
          if (!in_array($provider, self::PSEUDO_PROVIDERS, TRUE)) {
            $this->modules[$provider] = TRUE;
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function finalize(): array {
    $modules_list = array_keys($this->modules);
    sort($modules_list);

    $bundles_list = array_values($this->bundles);
    usort($bundles_list, static fn (array $a, array $b): int =>
      [$a['entity_type'], $a['bundle']] <=> [$b['entity_type'], $b['bundle']]);

    $fields_list = array_values($this->fields);
    usort($fields_list, static fn (array $a, array $b): int =>
      [$a['entity_type'], $a['bundle'], $a['field']] <=> [$b['entity_type'], $b['bundle'], $b['field']]);

    return [
      'modules' => $modules_list,
      'bundles' => $bundles_list,
      'fields' => $fields_list,
    ];
  }

}
