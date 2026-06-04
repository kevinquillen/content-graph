<?php

declare(strict_types=1);

namespace Drupal\content_graph_canvas_migration\Scaffold;

/**
 * One Cohesion dropzone, normalized for scaffolding purposes.
 *
 * Dropzones (`uid="component-drop-zone-placeholder"` in the canvas
 * tree) map directly to Canvas SDC slots. The slot's machine name
 * is sanitized from the dropzone's title (or `content` as the
 * single-dropzone default).
 *
 * `cohesionDropzoneUuid` is the source key used in
 * `CanvasMigrationMapping::slot_mapping` — same stability
 * properties as `NormalizedField::cohesionFieldUuid`.
 */
final readonly class NormalizedSlot {

  public function __construct(
    public string $cohesionDropzoneUuid,
    public string $machineName,
    public string $title,
  ) {
  }

}
