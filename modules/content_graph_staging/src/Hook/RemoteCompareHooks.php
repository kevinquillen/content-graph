<?php

declare(strict_types=1);

namespace Drupal\content_graph_staging\Hook;

use Drupal\Core\Entity\ContentEntityFormInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\content_graph_staging\Form\RemoteCompareElement;

/**
 * Attaches the remote comparison panel to content entity forms.
 */
final class RemoteCompareHooks {

  public function __construct(
    private readonly RemoteCompareElement $element,
  ) {
  }

  /**
   * Implements hook_form_alter().
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    $formObject = $form_state->getFormObject();
    if (!$formObject instanceof ContentEntityFormInterface) {
      return;
    }
    $entity = $formObject->getEntity();

    if (!$entity instanceof ContentEntityInterface) {
      return;
    }
    // The panel reports what another environment holds for this
    // content, so seeing it is bounded by being allowed to see the
    // content. The form already established that.
    if (!$entity->access('view')) {
      return;
    }
    $this->element->attach($form, $form_state, $entity);
  }

}
