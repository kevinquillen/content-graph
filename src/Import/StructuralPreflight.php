<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Default structural preflight against the target site.
 *
 * Order matches the contract documented in
 * .plan/content-graph-promotion.md: modules first, bundles second, fields
 * last. Earlier failures still allow later checks to run so the operator
 * gets one complete report per dry run instead of fixing one error to
 * discover the next.
 *
 * The preflight intentionally does not enable modules, create bundles, or
 * register fields. content_graph owns content; CMI owns config. If the
 * target is missing structure, the remediation is `drush config:import`
 * (or equivalent), not a side effect of an import.
 */
final readonly class StructuralPreflight implements StructuralPreflightInterface {

  public function __construct(
    private ModuleHandlerInterface $moduleHandler,
    private EntityTypeBundleInfoInterface $bundleInfo,
    private EntityFieldManagerInterface $fieldManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function check(array $requires): array {
    $findings = [];

    foreach ($requires['modules'] ?? [] as $module) {
      if (!is_string($module) || $module === '') {
        continue;
      }
      if (!$this->moduleHandler->moduleExists($module)) {
        $findings[] = [
          'code' => 'missing_module',
          'message' => sprintf('Module "%s" is required by the package but is not enabled on the target.', $module),
          'name' => $module,
        ];
      }
    }

    foreach ($requires['bundles'] ?? [] as $bundle) {
      if (!is_array($bundle) || empty($bundle['entity_type']) || empty($bundle['bundle'])) {
        continue;
      }
      $info = $this->bundleInfo->getBundleInfo($bundle['entity_type']);
      if (!isset($info[$bundle['bundle']])) {
        $findings[] = [
          'code' => 'missing_bundle',
          'message' => sprintf(
            'Bundle "%s" of entity type "%s" is required but does not exist on the target.',
            $bundle['bundle'],
            $bundle['entity_type'],
          ),
          'entity_type' => $bundle['entity_type'],
          'bundle' => $bundle['bundle'],
        ];
      }
    }

    foreach ($requires['fields'] ?? [] as $field) {
      if (
        !is_array($field)
        || empty($field['entity_type'])
        || empty($field['bundle'])
        || empty($field['field'])
        || empty($field['type'])
      ) {
        continue;
      }
      $definitions = $this->fieldManager->getFieldDefinitions($field['entity_type'], $field['bundle']);
      if (!isset($definitions[$field['field']])) {
        $findings[] = [
          'code' => 'missing_field',
          'message' => sprintf(
            'Field "%s" on %s.%s is required but does not exist on the target.',
            $field['field'],
            $field['entity_type'],
            $field['bundle'],
          ),
          'entity_type' => $field['entity_type'],
          'bundle' => $field['bundle'],
          'field' => $field['field'],
        ];
        continue;
      }
      $actualType = $definitions[$field['field']]->getType();
      if ($actualType !== $field['type']) {
        $findings[] = [
          'code' => 'field_type_mismatch',
          'message' => sprintf(
            'Field "%s" on %s.%s has type "%s" on the target but the package expects "%s".',
            $field['field'],
            $field['entity_type'],
            $field['bundle'],
            $actualType,
            $field['type'],
          ),
          'entity_type' => $field['entity_type'],
          'bundle' => $field['bundle'],
          'field' => $field['field'],
          'expected' => $field['type'],
          'actual' => $actualType,
        ];
      }
    }

    return [
      'passed' => $findings === [],
      'findings' => $findings,
    ];
  }

}
