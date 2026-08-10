<?php

declare(strict_types=1);

namespace Drupal\content_graph\Form;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\content_graph\Package\ContentPackageBuilderInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Admin form for building promotion packages without Drush.
 *
 * Mirrors the cgxp / cgpp Drush surface in three modes:
 *
 *   - Pick roots: comma-separated entity_type:uuid pairs (advanced
 *     operators with the IDs in hand).
 *   - Whole graph: every indexed entity.
 *   - By entity type: a subset of entity types, all entities of each.
 *
 * Preview shows the manifest counts, requires block, and warnings
 * without writing a zip. Build & download streams the package as a
 * BinaryFileResponse and deletes the temp file after the response
 * sends.
 *
 * Heavy exports should still go through Drush (cgxp --chunk-size=...)
 * because the form path runs in one HTTP request and is bounded by
 * the PHP execution time limit. The UI is convenient for moderate
 * closures, not bulk migrations.
 */
final class ContentGraphPromoteForm extends FormBase {

  public function __construct(
    protected ContentPackageBuilderInterface $packageBuilder,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected FileSystemInterface $fileSystem,
    protected AccountInterface $currentUser,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(ContentPackageBuilderInterface::class),
      $container->get('entity_type.manager'),
      $container->get('entity_type.bundle.info'),
      $container->get('file_system'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_graph_promote_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Selection mode'),
      '#options' => [
        'roots' => $this->t('Pick roots (one or more entity_type:uuid pairs)'),
        'types' => $this->t('All entities of selected types'),
        'all' => $this->t('Every indexed entity (whole graph)'),
      ],
      '#default_value' => 'roots',
      '#required' => TRUE,
    ];

    $form['roots'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Root selectors'),
      '#description' => $this->t('Comma- or newline-separated <code>entity_type:uuid</code> pairs.'),
      '#rows' => 4,
      '#states' => [
        'visible' => [':input[name="mode"]' => ['value' => 'roots']],
        'required' => [':input[name="mode"]' => ['value' => 'roots']],
      ],
    ];

    $form['entity_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Entity types'),
      '#options' => $this->indexableEntityTypeOptions(),
      '#states' => [
        'visible' => [':input[name="mode"]' => ['value' => 'types']],
      ],
    ];

    $form['include_private'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include private:// file bytes'),
      '#description' => $this->t('Off by default. Turn on only when promoting to a target that needs access-controlled assets.'),
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Preview plan'),
      '#submit' => ['::submitPreview'],
    ];
    $form['actions']['build'] = [
      '#type' => 'submit',
      '#value' => $this->t('Build & download package'),
      '#submit' => ['::submitBuild'],
    ];

    if ($preview = $form_state->get('preview')) {
      $form['preview'] = $this->renderPreview($preview);
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Routed to one of the specific submit handlers; this satisfies
    // FormBase's abstract method without executing in normal flow.
  }

  /**
   * Preview action: runs the planner and renders manifest + counts.
   */
  public function submitPreview(array &$form, FormStateInterface $form_state): void {
    try {
      [$roots, $entityTypes] = $this->resolveSelection($form_state);
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $opts = ['include_private' => (bool) $form_state->getValue('include_private')];
    if ($entityTypes !== NULL || $form_state->getValue('mode') === 'all') {
      $preview = $this->packageBuilder->previewBulk(
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }
    else {
      $preview = $this->packageBuilder->preview(
        roots: $roots,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }

    $form_state->set('preview', $preview);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Build action: writes a temp zip and streams it as a download.
   *
   * The response is handed to the form state rather than returned.
   * FormSubmitter::doSubmitForm() discards whatever a #submit callback
   * returns and reads the response off the form state instead, so
   * returning it here built the package, dropped the response on the
   * floor, and let the form fall through to its default redirect. The
   * page appeared to reload with nothing to show for it.
   */
  public function submitBuild(array &$form, FormStateInterface $form_state): void {
    try {
      [$roots, $entityTypes] = $this->resolveSelection($form_state);
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $tempPath = $this->fileSystem->tempnam('temporary://', 'cg-package-');
    $tempReal = $tempPath === FALSE ? FALSE : $this->fileSystem->realpath($tempPath);
    if ($tempReal === FALSE) {
      $this->messenger()->addError($this->t('Failed to allocate temp file for the package.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $opts = ['include_private' => (bool) $form_state->getValue('include_private')];
    if ($entityTypes !== NULL || $form_state->getValue('mode') === 'all') {
      $report = $this->packageBuilder->buildBulk(
        outputPath: $tempReal,
        entityTypes: $entityTypes,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }
    else {
      $report = $this->packageBuilder->build(
        roots: $roots,
        outputPath: $tempReal,
        operatorUuid: $this->operatorUuid(),
        options: $opts,
      );
    }

    $filename = sprintf('content-graph-%s.zip', substr($report['package_uuid'], 0, 8));
    $response = new BinaryFileResponse($tempReal);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
    $response->headers->set('Content-Type', 'application/zip');
    $response->deleteFileAfterSend(TRUE);
    $form_state->setResponse($response);
  }

  /**
   * Resolves the form's selection into [roots, ?entityTypes].
   *
   * @return array{0: list<array{entity_type: string, uuid: string}>, 1: list<string>|null}
   *   A tuple of the selected root descriptors and the selected entity type
   *   list, with NULL for the list when roots mode is used.
   */
  private function resolveSelection(FormStateInterface $form_state): array {
    $mode = (string) $form_state->getValue('mode');
    if ($mode === 'roots') {
      $raw = (string) $form_state->getValue('roots');
      $roots = [];
      foreach (preg_split('/[\s,]+/', trim($raw)) ?: [] as $token) {
        if ($token === '') {
          continue;
        }
        $parts = explode(':', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
          throw new \InvalidArgumentException(sprintf('Invalid root selector "%s"; expected entity_type:uuid.', $token));
        }
        $roots[] = ['entity_type' => $parts[0], 'uuid' => $parts[1]];
      }
      if ($roots === []) {
        throw new \InvalidArgumentException('At least one root selector is required.');
      }
      return [$roots, NULL];
    }
    if ($mode === 'types') {
      $selected = array_values(array_filter((array) $form_state->getValue('entity_types')));
      if ($selected === []) {
        throw new \InvalidArgumentException('Pick at least one entity type.');
      }
      return [[], $selected];
    }
    return [[], NULL];
  }

  /**
   * Builds the entity type checkbox options for content entity types.
   *
   * @return array<string, string>
   *   Option labels keyed by entity type ID.
   */
  private function indexableEntityTypeOptions(): array {
    $out = [];
    foreach ($this->entityTypeManager->getDefinitions() as $id => $definition) {
      if ($definition->entityClassImplements(ContentEntityInterface::class)) {
        $out[$id] = $definition->getLabel() . ' (' . $id . ')';
      }
    }
    asort($out);
    return $out;
  }

  /**
   * Renders the preview render array.
   */
  private function renderPreview(array $preview): array {
    $manifest = $preview['manifest'] ?? [];
    $report = $preview['report'] ?? [];
    $counts = $report['counts'] ?? [];

    $rows = [];
    foreach (['entities', 'edges', 'assets'] as $key) {
      $rows[] = [ucfirst($key), (string) ($counts[$key] ?? 0)];
    }
    $build = [
      '#type' => 'details',
      '#title' => $this->t('Plan preview'),
      '#open' => TRUE,
    ];
    $build['counts'] = [
      '#type' => 'table',
      '#header' => [$this->t('What'), $this->t('Count')],
      '#rows' => $rows,
    ];

    if (!empty($manifest['requires']['modules'])) {
      $build['requires_modules'] = [
        '#markup' => '<p><strong>' . $this->t('Required modules on target:') . '</strong> '
        . htmlspecialchars(implode(', ', $manifest['requires']['modules']), ENT_QUOTES, 'UTF-8')
        . '</p>',
      ];
    }
    if (!empty($report['warnings'])) {
      $build['warnings'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Warnings'),
        '#items' => array_map(static fn ($w) => htmlspecialchars((string) $w, ENT_QUOTES, 'UTF-8'), $report['warnings']),
      ];
    }
    return $build;
  }

  /**
   * Returns the current user's UUID for manifest attribution.
   */
  private function operatorUuid(): ?string {
    $account = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return $account instanceof EntityInterface ? (string) $account->uuid() : NULL;
  }

}
