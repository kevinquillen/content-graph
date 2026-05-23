<?php

declare(strict_types=1);

namespace Drupal\content_graph_neo4j\Form;

use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Admin form for the Neo4j submodule's runtime configuration.
 *
 * Connection details (URI, credentials) intentionally live in
 * `$settings` in settings.php so per-environment values aren't shared
 * via config-sync. This form covers the parts that DO want to ride
 * config: sync mode, entity-type allowlist, batch size, uninstall
 * behavior.
 *
 * The header status block surfaces whether $settings is populated so
 * operators can spot misconfiguration without leaving the page.
 */
final class Neo4jSettingsForm extends ConfigFormBase {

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
    return 'content_graph_neo4j_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['content_graph_neo4j.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('content_graph_neo4j.settings');

    $form['connection_status'] = $this->buildConnectionStatusBlock();

    $form['sync_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Sync mode'),
      '#default_value' => $config->get('sync_mode') ?: 'queued',
      '#options' => [
        'queued' => $this->t('Queued (recommended). Entity changes enqueue a sync job; Drupal\'s queue runner processes asynchronously. Saves stay fast even when Neo4j is slow.'),
        'incremental' => $this->t('Incremental. Sync runs inline on every entity save and delete. Lowest latency, but a slow Neo4j slows down content edits and any sync error surfaces to the editor.'),
        'disabled' => $this->t('Disabled. Hooks are no-ops. Reconcile manually via <code>drush content-graph:neo4j-sync</code>.'),
      ],
      '#description' => $this->t('Production sites should use <em>queued</em> and run <code>drush queue:run content_graph_neo4j_sync</code> on a frequent cron (every 1–5 minutes).'),
    ];

    $form['entity_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Entity types to mirror'),
      '#options' => $this->contentEntityTypeOptions(),
      '#default_value' => (array) ($config->get('entity_types') ?? []),
      '#description' => $this->t('Leave all unchecked to mirror every content entity type. Check specific types to opt out of noisy ones (<code>path_alias</code>, <code>shortcut</code>, etc.). Affects the live hooks; <code>drush content-graph:neo4j-sync --entity-types=…</code> can override per run.'),
    ];

    $form['batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Bulk sync batch size'),
      '#default_value' => (int) ($config->get('batch_size') ?? 500),
      '#min' => 1,
      '#max' => 10000,
      '#description' => $this->t('Page size used by <code>drush content-graph:neo4j-sync</code> when walking the SQL projection. Larger values mean fewer round trips but more memory per page.'),
    ];

    $form['purge_on_uninstall'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Purge the :Entity / :File subgraph on uninstall'),
      '#default_value' => (bool) ($config->get('purge_on_uninstall') ?? TRUE),
      '#description' => $this->t('When checked, uninstalling this submodule drops every node and relationship this module created in Neo4j. Other graphs in the same database are untouched. Disable if you intend to re-enable the module later and want the mirror preserved.'),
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
    // Cast entity_types checkboxes back to a clean list (drop FALSE keys
    // that checkboxes returns for un-checked options).
    $entityTypes = array_values(array_filter((array) $form_state->getValue('entity_types')));

    $this->config('content_graph_neo4j.settings')
      ->set('sync_mode', (string) $form_state->getValue('sync_mode'))
      ->set('entity_types', $entityTypes)
      ->set('batch_size', (int) $form_state->getValue('batch_size'))
      ->set('purge_on_uninstall', (bool) $form_state->getValue('purge_on_uninstall'))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Builds the connection-status panel rendered at the top of the form.
   *
   * Read-only — does not attempt to actually contact Neo4j (that would
   * pin the form render on an external service). Tells the operator
   * whether $settings is populated and points them at the drush command
   * for an end-to-end check.
   */
  private function buildConnectionStatusBlock(): array {
    $settings = Settings::get('content_graph_neo4j');
    $configured = is_array($settings) && !empty($settings['uri']);
    if ($configured) {
      $message = $this->t(
        'Connection configured: <code>@uri</code>. Run <code>drush content-graph:neo4j-status</code> from the command line to verify the server is reachable.',
        ['@uri' => (string) $settings['uri']],
      );
      $type = 'status';
    }
    else {
      $message = $this->t(
        '<strong>$settings["content_graph_neo4j"]</strong> is not configured in <code>settings.php</code>. Until it is, sync will fail at runtime and the drush commands will refuse to run. See the submodule README for the snippet.',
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
   * Returns content entity type ids keyed by label for the allowlist.
   *
   * Limited to content entity types because config entities aren't
   * indexed by the projection; offering them in the allowlist would
   * be confusing.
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
