<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Entity;

use Drupal\content_graph_staging\StagingDestinationInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the StagingDestination config entity.
 *
 * @see \Drupal\content_graph_staging\StagingDestinationInterface
 */
#[ConfigEntityType(
  id: 'staging_destination',
  label: new TranslatableMarkup('Remote destination'),
  label_collection: new TranslatableMarkup('Remote destinations'),
  label_singular: new TranslatableMarkup('remote destination'),
  label_plural: new TranslatableMarkup('remote destinations'),
  config_prefix: 'destination',
  admin_permission: 'administer content graph staging',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
    // Required for the draggable collection page, not decoration.
    // DraggableListBuilder reads weightKey from this key alone, and
    // without it silently degrades to a plain non-form table: no drag
    // handles, no weight element, and no reordering.
    'weight' => 'weight',
  ],
  config_export: [
    'id',
    'label',
    'base_url',
    'auth_username',
    'key_id',
    'timeout_seconds',
    'insecure_allowed',
    'protected',
    'weight',
  ],
  handlers: [
    'list_builder' => 'Drupal\content_graph_staging\StagingDestinationListBuilder',
    'form' => [
      'default' => 'Drupal\content_graph_staging\Form\StagingDestinationForm',
      'add' => 'Drupal\content_graph_staging\Form\StagingDestinationForm',
      'edit' => 'Drupal\content_graph_staging\Form\StagingDestinationForm',
      'delete' => 'Drupal\Core\Entity\EntityDeleteForm',
    ],
    'route_provider' => [
      'html' => 'Drupal\Core\Entity\Routing\AdminHtmlRouteProvider',
    ],
  ],
  links: [
    'collection' => '/admin/config/services/content-graph/destinations',
    'add-form' => '/admin/config/services/content-graph/destinations/add',
    'edit-form' => '/admin/config/services/content-graph/destinations/{staging_destination}',
    'delete-form' => '/admin/config/services/content-graph/destinations/{staging_destination}/delete',
  ],
)]
final class StagingDestination extends ConfigEntityBase implements StagingDestinationInterface {

  /**
   * Machine name.
   */
  protected string $id;

  /**
   * Human-readable label shown in pickers and listings.
   */
  protected string $label;

  /**
   * Remote site base URL (no trailing slash).
   *
   * The dispatcher appends `/content-graph/import-async`.
   */
  protected string $base_url = '';

  /**
   * Basic auth username for the push.
   */
  protected string $auth_username = '';

  /**
   * Key module key id resolving to the auth password.
   *
   * Stored as a string reference, NOT the secret itself. The secret
   * lives in whatever backend Key is configured for (file, env var,
   * vault, etc.).
   */
  protected string $key_id = '';

  /**
   * Push timeout in seconds.
   */
  protected int $timeout_seconds = 600;

  /**
   * Whether to allow insecure TLS / plain HTTP.
   */
  protected bool $insecure_allowed = FALSE;

  /**
   * Whether dispatching requires the protected-destinations permission.
   */
  protected bool $protected = FALSE;

  /**
   * Ordering weight, set by dragging rows on the collection page.
   *
   * Destinations have no inherent order, so this is purely presentational:
   * it decides the sequence they appear in wherever an operator picks one.
   * That matters more than it sounds, because the bulk-form dropdown on
   * the Trash listing is where deletions get dispatched, and the first
   * entry in a dropdown is the one chosen by accident. Putting production
   * last is a governance affordance, not a cosmetic one.
   *
   * Read by ConfigEntityBase::sort() without any help from us: it sorts on
   * a `weight` property when there is one, and falls back to label.
   */
  protected int $weight = 0;

  /**
   * {@inheritdoc}
   */
  public function getBaseUrl(): string {
    return rtrim($this->base_url, '/');
  }

  /**
   * {@inheritdoc}
   */
  public function getAuthUsername(): string {
    // Trimmed because surrounding whitespace is invisible in the UI and in
    // config exports, but is sent verbatim in the basic auth header. A
    // stray space produces a username no Drupal account matches, so the
    // remote treats the push as anonymous and denies it on permission.
    return trim($this->auth_username);
  }

  /**
   * {@inheritdoc}
   */
  public function getKeyId(): string {
    return $this->key_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getTimeoutSeconds(): int {
    return max(1, $this->timeout_seconds);
  }

  /**
   * {@inheritdoc}
   */
  public function isInsecureAllowed(): bool {
    return $this->insecure_allowed;
  }

  /**
   * {@inheritdoc}
   */
  public function isProtected(): bool {
    return $this->protected;
  }

  /**
   * {@inheritdoc}
   */
  public function getWeight(): int {
    return $this->weight;
  }

  /**
   * {@inheritdoc}
   */
  public function setWeight(int $weight): static {
    $this->weight = $weight;
    return $this;
  }

}
