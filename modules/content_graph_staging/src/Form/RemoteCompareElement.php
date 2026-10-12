<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Form;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\content_graph\GraphIndexerInterface;
use Drupal\content_graph_staging\Remote\RemoteComparator;
use Drupal\content_graph_staging\Remote\RemoteComparison;
use Drupal\content_graph_staging\StagingDestinationInterface;

/**
 * The "compare with a remote" panel on an entity form.
 *
 * Nothing here contacts a destination during a normal form build. The
 * panel renders a button and waits: an edit form that blocks on an
 * outbound HTTP call would be slow for everyone and broken whenever
 * the far end is down, which is the wrong failure mode for a
 * convenience.
 *
 * Read-only. It reports what another environment holds and stops
 * there. Pulling is a separate problem: it is a write, it inherits the
 * conflict rules, and one entity can drag a closure of a hundred more.
 */
final class RemoteCompareElement {

  use StringTranslationTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RemoteComparator $comparator,
    private readonly GraphIndexerInterface $indexer,
    private readonly AccountInterface $currentUser,
    TranslationInterface $stringTranslation,
  ) {
    $this->setStringTranslation($stringTranslation);
  }

  /**
   * Attaches the panel to an entity form, when it applies.
   */
  public function attach(array &$form, FormStateInterface $form_state, ContentEntityInterface $entity): void {
    // A new entity has nothing to compare, and an unsaved uuid would
    // never exist anywhere else.
    if ($entity->isNew() || (string) $entity->uuid() === '') {
      return;
    }

    // Only graphed content: the comparison is between projection rows,
    // and a type the indexer skips has none on either side.
    if (!$this->indexer->supports($entity)) {
      return;
    }

    $destinations = $this->availableDestinations();

    if ($destinations === []) {
      return;
    }

    $form['content_graph_remote_compare'] = [
      '#type' => 'details',
      '#title' => $this->t('Compare with another environment'),
      '#group' => 'advanced',
      '#weight' => 100,
      '#tree' => TRUE,
    ];
    $form['content_graph_remote_compare']['destination'] = [
      '#type' => 'select',
      '#title' => $this->t('Environment'),
      '#options' => $destinations,
      '#default_value' => array_key_first($destinations),
    ];
    $form['content_graph_remote_compare']['check'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check for differences'),
      // Static callables, never [$this, ...]. The form array is
      // serialized into the form cache, so an object callback drags this
      // element in with it, and through it the comparator and the
      // database connection, which is not serializable.
      '#submit' => [[self::class, 'submitCheck']],
      // Nothing else on the form is validated: this reads a remote and
      // must not force an editor to fix unrelated required fields
      // before they can look.
      '#limit_validation_errors' => [['content_graph_remote_compare']],
      '#ajax' => [
        'callback' => [self::class, 'refresh'],
        'wrapper' => 'content-graph-remote-compare-result',
        'progress' => ['type' => 'throbber', 'message' => $this->t('Asking the remote...')],
      ],
      '#name' => 'content-graph-remote-compare',
    ];
    $form['content_graph_remote_compare']['result'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'content-graph-remote-compare-result'],
    ];

    $comparison = $form_state->get('content_graph_remote_comparison');
    $form['content_graph_remote_compare']['result']['content'] = $comparison instanceof RemoteComparison
      ? $this->render($comparison)
      : ['#markup' => '<p>' . $this->t('Not checked yet.') . '</p>'];
  }

  /**
   * Submit entry point, resolved from the container at call time.
   *
   * Static so the form cache serializes a class name rather than this
   * object and everything it holds.
   */
  public static function submitCheck(array &$form, FormStateInterface $form_state): void {
    \Drupal::service('content_graph_staging.remote_compare_element')
      ->doSubmitCheck($form, $form_state);
  }

  /**
   * AJAX callback returning just the result container.
   *
   * Static for the same reason, and it needs no services anyway.
   */
  public static function refresh(array &$form, FormStateInterface $form_state): array {
    return $form['content_graph_remote_compare']['result'];
  }

  /**
   * Runs the comparison and stashes it for the rebuild.
   */
  public function doSubmitCheck(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild(TRUE);

    $entity = $form_state->getFormObject()->getEntity();
    $destinationId = (string) $form_state->getValue(['content_graph_remote_compare', 'destination']);

    $destination = $this->entityTypeManager
      ->getStorage('staging_destination')
      ->load($destinationId);

    if (!$destination instanceof StagingDestinationInterface || !$entity instanceof ContentEntityInterface) {
      $form_state->set('content_graph_remote_comparison', new RemoteComparison(
        status: 'error',
        destinationLabel: $destinationId,
        message: (string) $this->t('That environment could not be loaded.'),
      ));
      return;
    }

    // A destination the operator may not use must not be reachable by
    // posting its id, regardless of what the select offered.
    if (!$this->mayUse($destination)) {
      $form_state->set('content_graph_remote_comparison', new RemoteComparison(
        status: 'forbidden',
        destinationLabel: (string) $destination->label(),
        message: (string) $this->t('You do not have permission to query that environment.'),
      ));
      return;
    }

    $form_state->set(
      'content_graph_remote_comparison',
      $this->comparator->compare($destination, $entity),
    );
  }

  /**
   * Renders a comparison outcome.
   */
  private function render(RemoteComparison $comparison): array {
    $name = $comparison->destinationLabel;

    $summary = match ($comparison->status) {
      'in_sync' => $this->t('@name holds the same version of this content.', ['@name' => $name]),
      'differs' => $this->t('@name holds a <strong>different</strong> version of this content.', ['@name' => $name]),
      'absent' => $this->t('@name does not have this content.', ['@name' => $name]),
      'bundle_mismatch' => $this->t('@name holds this uuid as different content.', ['@name' => $name]),
      'not_graphed' => $this->t('This content is not indexed locally yet.'),
      default => $this->t('@name could not be compared.', ['@name' => $name]),
    };

    $build = [
      'summary' => ['#markup' => '<p>' . $summary . '</p>'],
    ];
    if ($comparison->message !== NULL) {
      $build['message'] = [
        '#markup' => '<p>' . htmlspecialchars($comparison->message, ENT_QUOTES, 'UTF-8') . '</p>',
      ];
    }
    if ($comparison->remoteLabel !== NULL) {
      $build['their_label'] = [
        '#markup' => '<p>' . $this->t('Their title: %label', ['%label' => $comparison->remoteLabel]) . '</p>',
      ];
    }

    if ($comparison->differences !== []) {
      $rows = [];

      foreach ($comparison->differences as $difference) {
        $rows[] = [
          (string) ($difference['field'] ?? ''),
          (string) ($difference['kind'] ?? ''),
          $this->summarise($difference['target'] ?? NULL),
          $this->summarise($difference['packaged'] ?? NULL),
        ];
      }

      // Every field compared here is part of the document the hash is
      // computed from, so a "counts toward the hash" column would read
      // yes on every row.
      $build['differences'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Field'),
          $this->t('Change'),
          $this->t('Here'),
          $this->t('There'),
        ],
        '#rows' => $rows,
        '#caption' => $this->t('What differs'),
      ];
    }

    if ($comparison->differs()) {
      // Deliberately not a button. Pulling is a write with conflict
      // rules and a closure that can run to a hundred entities; it is
      // not something to offer casually beside a text field.
      $build['next'] = [
        '#markup' => '<p><em>' . $this->t(
          'Reviewing and applying their version is not available yet. Use the import screen with a package built there.',
        ) . '</em></p>',
      ];
    }

    return $build;
  }

  /**
   * Renders one side of a difference for a table cell.
   *
   * PayloadDiff has already truncated these; this only flattens the
   * remaining structure into something a cell can hold.
   */
  private function summarise(mixed $value): string {
    if ($value === NULL) {
      return '';
    }

    $flat = is_scalar($value) ? (string) $value : json_encode($value);

    return mb_strimwidth((string) $flat, 0, 120, '...');
  }

  /**
   * Destinations this operator may query, as select options.
   *
   * @return array<string, string>
   *   Labels keyed by destination ID.
   */
  private function availableDestinations(): array {
    $options = [];

    foreach ($this->entityTypeManager->getStorage('staging_destination')->loadMultiple() as $id => $destination) {
      if ($destination instanceof StagingDestinationInterface && $this->mayUse($destination)) {
        $options[(string) $id] = (string) $destination->label();
      }
    }

    return $options;
  }

  /**
   * Whether the current operator may query a destination.
   *
   * Reading a protected environment is at least as sensitive as writing
   * to one: it discloses content that may be embargoed here, so the
   * same permission gates both.
   */
  private function mayUse(StagingDestinationInterface $destination): bool {
    return !$destination->isProtected()
      || $this->currentUser->hasPermission('dispatch to protected destinations');
  }

}
