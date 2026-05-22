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
 */
final readonly class StructuralDependencyCollector implements StructuralDependencyCollectorInterface {

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private FieldTypePluginManagerInterface $fieldTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function collect(iterable $entities): array {
    $modules = [];
    $bundles = [];
    $fields = [];

    foreach ($entities as $entity) {
      if (!$entity instanceof ContentEntityInterface) {
        continue;
      }
      $entity_type_id = $entity->getEntityTypeId();
      $bundle = $entity->bundle();

      $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      if ($definition !== NULL) {
        $modules[$definition->getProvider()] = TRUE;
      }

      $bundles[$entity_type_id . ':' . $bundle] = [
        'entity_type' => $entity_type_id,
        'bundle' => $bundle,
      ];

      foreach ($entity->getFieldDefinitions() as $field_name => $field_definition) {
        if ($field_definition->isComputed()) {
          continue;
        }
        $type = $field_definition->getType();
        $key = $entity_type_id . ':' . $bundle . ':' . $field_name;
        $fields[$key] = [
          'entity_type' => $entity_type_id,
          'bundle' => $bundle,
          'field' => $field_name,
          'type' => $type,
        ];
        $field_type_definition = $this->fieldTypeManager->getDefinition($type, FALSE);
        if ($field_type_definition !== NULL && isset($field_type_definition['provider'])) {
          $modules[$field_type_definition['provider']] = TRUE;
        }
      }
    }

    $modules_list = array_keys($modules);
    sort($modules_list);

    $bundles_list = array_values($bundles);
    usort($bundles_list, static fn (array $a, array $b): int =>
      [$a['entity_type'], $a['bundle']] <=> [$b['entity_type'], $b['bundle']]);

    $fields_list = array_values($fields);
    usort($fields_list, static fn (array $a, array $b): int =>
      [$a['entity_type'], $a['bundle'], $a['field']] <=> [$b['entity_type'], $b['bundle'], $b['field']]);

    return [
      'modules' => $modules_list,
      'bundles' => $bundles_list,
      'fields' => $fields_list,
    ];
  }

}
