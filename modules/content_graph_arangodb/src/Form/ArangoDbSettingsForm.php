<?php

declare(strict_types=1);

namespace Drupal\content_graph_arangodb\Form;

use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Admin form for the ArangoDB submodule's runtime configuration.
 *
 * Same shape as the Neo4j submodule's settings form: sync mode,
 * entity-type allowlist, batch size, uninstall behavior. Connection
 * details stay in settings.php so per-environment credentials don't
 * ride config-sync.
 */
final class ArangoDbSettingsForm extends ConfigFormBase {

  public function __construct(
    $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_arangodb_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['content_graph_arangodb.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('content_graph_arangodb.settings');

    $form['connection_status'] = $this->buildConnectionStatusBlock();

    $form['sync_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Sync mode'),
      '#default_value' => $config->get('sync_mode') ?: 'queued',
      '#options' => [
        'queued' => $this->t('Queued (recommended). Entity changes enqueue a sync job; Drupal\'s queue runner processes asynchronously. Saves stay fast even when ArangoDB is slow.'),
        'incremental' => $this->t('Incremental. Sync runs inline on every entity save and delete. Lowest latency, but a slow ArangoDB slows down content edits.'),
        'disabled' => $this->t('Disabled. Hooks are no-ops. Reconcile manually via <code>drush content-graph:arangodb-sync</code>.'),
      ],
      '#description' => $this->t('Production sites should use <em>queued</em> and run <code>drush queue:run content_graph_arangodb_sync</code> on a frequent cron (every 1–5 minutes).'),
    ];

    $form['entity_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Entity types to mirror'),
      '#options' => $this->contentEntityTypeOptions(),
      '#default_value' => (array) ($config->get('entity_types') ?? []),
      '#description' => $this->t('Leave all unchecked to mirror every content entity type. Check specific types to opt out of noisy ones (<code>path_alias</code>, <code>shortcut</code>, etc.).'),
    ];

    $form['batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Bulk sync batch size'),
      '#default_value' => (int) ($config->get('batch_size') ?? 500),
      '#min' => 1,
      '#max' => 10000,
      '#description' => $this->t('Page size used by <code>drush content-graph:arangodb-sync</code> when walking the SQL projection. Larger values mean fewer round trips but more memory per page.'),
    ];

    $form['purge_on_uninstall'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Drop the module-owned collections on uninstall'),
      '#default_value' => (bool) ($config->get('purge_on_uninstall') ?? TRUE),
      '#description' => $this->t('When checked, uninstalling this submodule drops the cg_entities, cg_files, cg_references collections and the named graph from ArangoDB. Other collections / databases are untouched. Disable if you intend to re-enable later and want the mirror preserved.'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $batchSize = (int) $form_state->getValue('batch_size');
    if ($batchSize < 1) {
      $form_state->setErrorByName('batch_size', $this->t('Batch size must be at least 1.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $entityTypes = array_values(array_filter((array) $form_state->getValue('entity_types')));

    $this->config('content_graph_arangodb.settings')
      ->set('sync_mode', (string) $form_state->getValue('sync_mode'))
      ->set('entity_types', $entityTypes)
      ->set('batch_size', (int) $form_state->getValue('batch_size'))
      ->set('purge_on_uninstall', (bool) $form_state->getValue('purge_on_uninstall'))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Read-only connection-status panel. Does not contact ArangoDB.
   */
  private function buildConnectionStatusBlock(): array {
    $settings = Settings::get('content_graph_arangodb');
    $configured = is_array($settings) && !empty($settings['endpoint']);
    if ($configured) {
      $message = $this->t(
        'Connection configured: <code>@endpoint</code> database <code>@database</code>. Run <code>drush content-graph:arangodb-status</code> from the command line to verify the server is reachable.',
        [
          '@endpoint' => (string) $settings['endpoint'],
          '@database' => (string) ($settings['database'] ?? '_system'),
        ],
      );
      $type = 'status';
    }
    else {
      $message = $this->t(
        '<strong>$settings["content_graph_arangodb"]</strong> is not configured in <code>settings.php</code>. Until it is, sync will fail at runtime and the drush commands will refuse to run. See the submodule README for the snippet.',
      );
      $type = 'warning';
    }
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['messages', 'messages--' . $type]],
      'message' => ['#markup' => $message],
    ];
  }

  /**
   * Content entity type ids keyed by label.
   */
  private function contentEntityTypeOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if ($definition->entityClassImplements('Drupal\Core\Entity\ContentEntityInterface')) {
        $options[$id] = $this->t('@label (<code>@id</code>)', [
          '@label' => $definition->getLabel(),
          '@id' => $id,
        ]);
      }
    }
    ksort($options);
    return $options;
  }

}
