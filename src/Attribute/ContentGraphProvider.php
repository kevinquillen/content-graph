<?php

declare(strict_types=1);

namespace Drupal\content_graph\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a content graph provider plugin attribute.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ContentGraphProvider extends Plugin {

  /**
   * Constructs a content graph provider attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable plugin label.
   * @param int $priority
   *   Higher priority providers run first.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly int $priority = 0,
  ) {
  }

}
