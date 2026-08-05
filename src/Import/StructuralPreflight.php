<?php

declare(strict_types=1);

namespace Drupal\content_graph\Import;

use Drupal\content_graph\TrashBridge;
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
    private TrashBridge $trash,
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
          'message' => $this->missingFieldMessage($field),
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
      elseif (
        $field['field'] === TrashBridge::DELETED_FIELD
        && $field['type'] === 'timestamp'
        && !$this->trash->isEnabledFor($field['entity_type'], $field['bundle'])
      ) {
        $findings[] = [
          'code' => 'trash_bundle_not_enabled',
          'message' => sprintf(
            'Trash is not enabled for bundle "%s" of entity type "%s" on the target. Add that bundle to trash.settings enabled_entity_types before importing its deletion state.',
            $field['bundle'],
            $field['entity_type'],
          ),
          'entity_type' => $field['entity_type'],
          'bundle' => $field['bundle'],
          'field' => $field['field'],
        ];
      }
    }

    return [
      'passed' => $findings === [],
      'findings' => $findings,
    ];
  }

  /**
   * Explains a missing field, naming the real remedy where one is known.
   *
   * Trash's `deleted` field earns a special case because it is the
   * mismatch operators actually hit. Deletion promotes as trash state, so
   * a source with Trash enabled for an entity type packages a `deleted`
   * value; a target without it has nowhere to put that value and blocking
   * is the right outcome. But the generic message sends the operator
   * looking for a field to create, and the fix is a line of trash.settings
   * on the target — or Trash itself, if the site does not have it.
   *
   * Recognised by name and type together, so a site's own field called
   * `deleted` does not collect misleading advice.
   *
   * @param array{entity_type: string, bundle: string, field: string, type: string} $field
   *   The required field the target does not have.
   */
  private function missingFieldMessage(array $field): string {
    $message = sprintf(
      'Field "%s" on %s.%s is required but does not exist on the target.',
      $field['field'],
      $field['entity_type'],
      $field['bundle'],
    );

    if ($field['field'] !== 'deleted' || $field['type'] !== 'timestamp') {
      return $message;
    }

    return $message . ' ' . ($this->moduleHandler->moduleExists('trash')
      ? sprintf(
        'This is Trash\'s soft-deletion field. The source has Trash enabled for "%s" and this site does not, so it cannot record that content was deleted. Add "%s" to trash.settings enabled_entity_types here.',
        $field['entity_type'],
        $field['entity_type'],
      )
      : sprintf(
        'This is Trash\'s soft-deletion field. The source promotes deletions as trash state and this site does not have Trash installed, so it cannot record that content was deleted. Install the trash module and enable it for "%s".',
        $field['entity_type'],
      ));
  }

}
