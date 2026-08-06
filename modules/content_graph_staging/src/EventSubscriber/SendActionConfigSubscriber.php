<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\EventSubscriber;

use Drupal\content_graph_staging\SendActionSynchronizer;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Rebuilds the send actions when the settings that decide them change.
 *
 * Which entity types can have a deletion dispatched is derived from two
 * config objects rather than stored: Trash's enabled types, and
 * content_graph's graph scope. Deriving means nothing tells the actions
 * when the answer changes, and a stale set is not inert — a missing action
 * makes the feature look broken on a listing that should have it, and a
 * leftover one offers a dispatch that fails.
 */
final class SendActionConfigSubscriber implements EventSubscriberInterface {

  /**
   * The config objects whose contents decide the answer.
   */
  private const WATCHED = [
    'trash.settings',
    'content_graph.settings',
  ];

  public function __construct(
    private readonly SendActionSynchronizer $synchronizer,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::SAVE => ['onSave'],
    ];
  }

  /**
   * Re-syncs when a watched config object is saved.
   */
  public function onSave(ConfigCrudEvent $event): void {
    if (in_array($event->getConfig()->getName(), self::WATCHED, TRUE)) {
      $this->synchronizer->sync();
    }
  }

}
