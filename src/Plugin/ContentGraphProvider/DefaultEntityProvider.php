<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides graph support for node entities.
 */
#[ContentGraphProvider(
  id: 'default_entity',
  label: new TranslatableMarkup('Default entity provider'),
  priority: -100,
)]
class DefaultEntityProvider extends PluginBase implements ContentGraphProviderInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs a default entity provider.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, used to resolve link field entity URIs.
   * @param \Drupal\content_graph\Package\ContentEntitySerializerInterface $packageSerializer
   *   The package serializer used for promotion exports.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ContentEntitySerializerInterface $packageSerializer,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get(ContentEntitySerializerInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   *
   * Acts as the catch-all provider: supports every content entity that no
   * higher-priority provider has already claimed. Specialized providers
   * (file_asset, media, taxonomy, user) still match first because their
   * priority outranks this one — they exist for behavior they layer on top
   * of the default, not for opting their entity type in.
   *
   * To exclude an entity type from indexing, register a provider with
   * higher priority whose discoverEdges() returns [] and use the
   * --entity-types option on `drush cgr` to keep it out of bulk rebuilds.
   *
   * Returns FALSE for any entity that doesn't expose a UUID. Some contrib
   * entity types (votingapi's vote_result, history entries, log records)
   * declare a `uuid` key in their annotation but override
   * `baseFieldDefinitions()` without calling `parent::baseFieldDefinitions()`
   * — so the inherited uuid base field is dropped and `$entity->uuid()`
   * returns NULL. Without a stable UUID we can't write a unique row to
   * `content_graph_entity` (every such entity would collide on the
   * `(entity_type, uuid)` unique key), so the right call is to skip the
   * type entirely.
   */
  public function supports(EntityInterface $entity): bool {
    if (!$entity instanceof ContentEntityInterface) {
      return FALSE;
    }
    $uuid = $entity->uuid();
    return $uuid !== NULL && $uuid !== '';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(EntityInterface $entity): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * Delegates to the generic ContentEntitySerializer. Providers for entity
   * types that need to strip or augment fields (users, paragraphs, layout
   * builder) should override this and call $this->packageSerializer
   * themselves before applying their per-type policy.
   */
  public function serializeForPackage(EntityInterface $entity): array {
    if (!$entity instanceof ContentEntityInterface) {
      return [];
    }
    return $this->packageSerializer->serialize($entity);
  }

  /**
   * {@inheritdoc}
   *
   * Catch-all default: hash every field on the entity. Specialized
   * providers that strip volatile or sensitive fields from the
   * package payload (UserProvider, future ParagraphProvider, etc.)
   * override this to keep the hash narrowed to the same field set.
   */
  public function hashableFields(EntityInterface $entity): ?array {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function discoverEdges(EntityInterface $entity): array {
    if (!$entity instanceof ContentEntityInterface) {
      return [];
    }

    $edges = [];
    $source_revision_id = method_exists($entity, 'getRevisionId') ? $entity->getRevisionId() : NULL;
    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if (!$entity->hasField($field_name) || $definition->isComputed()) {
        continue;
      }
      $field_type = $definition->getType();
      if (in_array($field_type, ['entity_reference', 'entity_reference_revisions', 'file', 'image'], TRUE)) {
        foreach ($this->discoverReferenceEdges($entity, $field_name, $definition, $field_type, $source_revision_id) as $edge) {
          $edges[] = $edge;
        }
        continue;
      }
      if ($field_type === 'link') {
        foreach ($this->discoverLinkEdges($entity, $field_name, $definition, $source_revision_id) as $edge) {
          $edges[] = $edge;
        }
      }
    }
    usort($edges, fn (array $a, array $b): int => [$a['field_name'], $a['delta']] <=> [$b['field_name'], $b['delta']]);
    return $edges;
  }

  /**
   * Builds edges for entity_reference/file/image fields.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The source entity.
   * @param string $field_name
   *   The field name.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The field definition.
   * @param string $field_type
   *   The field type ID.
   * @param int|string|null $source_revision_id
   *   The source revision ID.
   *
   * @return array
   *   Edge rows ready for insertion.
   */
  private function discoverReferenceEdges(
    ContentEntityInterface $entity,
    string $field_name,
    FieldDefinitionInterface $definition,
    string $field_type,
    int|string|null $source_revision_id,
  ): array {
    $edges = [];
    $target_type = $definition->getSetting('target_type') ?: $this->targetTypeFromField($field_type);
    foreach ($entity->get($field_name) as $delta => $item) {
      if (empty($item->target_id)) {
        continue;
      }
      $target = $item->entity ?? NULL;
      $resolved_target_type = $target?->getEntityTypeId() ?? (string) $target_type;
      $target_revision_id = $this->targetRevisionId($item, $target);
      $edges[] = [
        'source_entity_type' => $entity->getEntityTypeId(),
        'source_uuid' => (string) $entity->uuid(),
        'source_revision_id' => $source_revision_id !== NULL ? (string) $source_revision_id : NULL,
        'source_langcode' => $entity->language()->getId(),
        'field_name' => $field_name,
        'field_type' => $field_type,
        'delta' => (int) $delta,
        'target_entity_type' => $resolved_target_type,
        'target_uuid' => $target?->uuid(),
        'target_id' => (string) $item->target_id,
        'target_revision_id' => $target_revision_id,
        'edge_kind' => $this->edgeKind($field_type, (string) $resolved_target_type),
        'required' => $definition->isRequired() ? 1 : 0,
      ];
    }
    return $edges;
  }

  /**
   * Builds edges for link fields whose URI points at an entity.
   *
   * Link items with non-entity URIs (http://, mailto:, internal:) are ignored
   * because they are not graph dependencies.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The source entity.
   * @param string $field_name
   *   The field name.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   The field definition.
   * @param int|string|null $source_revision_id
   *   The source revision ID.
   *
   * @return array
   *   Edge rows ready for insertion.
   */
  private function discoverLinkEdges(
    ContentEntityInterface $entity,
    string $field_name,
    FieldDefinitionInterface $definition,
    int|string|null $source_revision_id,
  ): array {
    $edges = [];
    foreach ($entity->get($field_name) as $delta => $item) {
      $uri = is_string($item->uri ?? NULL) ? $item->uri : '';
      if (!str_starts_with($uri, 'entity:')) {
        continue;
      }
      $rest = substr($uri, strlen('entity:'));
      $slash = strpos($rest, '/');
      if ($slash === FALSE) {
        continue;
      }
      $target_type = substr($rest, 0, $slash);
      $target_id = strtok(substr($rest, $slash + 1), '?#');
      if ($target_type === '' || $target_id === '' || $target_id === FALSE) {
        continue;
      }
      if (!$this->entityTypeManager->hasDefinition($target_type)) {
        continue;
      }
      $target = $this->entityTypeManager->getStorage($target_type)->load($target_id);
      $edges[] = [
        'source_entity_type' => $entity->getEntityTypeId(),
        'source_uuid' => (string) $entity->uuid(),
        'source_revision_id' => $source_revision_id !== NULL ? (string) $source_revision_id : NULL,
        'source_langcode' => $entity->language()->getId(),
        'field_name' => $field_name,
        'field_type' => 'link',
        'delta' => (int) $delta,
        'target_entity_type' => $target_type,
        'target_uuid' => $target instanceof EntityInterface ? (string) $target->uuid() : NULL,
        'target_id' => (string) $target_id,
        'target_revision_id' => ($target && method_exists($target, 'getRevisionId') && $target->getRevisionId() !== NULL) ? (string) $target->getRevisionId() : NULL,
        'edge_kind' => 'link',
        'required' => $definition->isRequired() ? 1 : 0,
      ];
    }
    return $edges;
  }

  /**
   * Gets a fallback target entity type for typed file fields.
   *
   * @param string $field_type
   *   The field type ID.
   *
   * @return string
   *   The target entity type ID, or an empty string when unknown.
   */
  private function targetTypeFromField(string $field_type): string {
    return in_array($field_type, ['file', 'image'], TRUE) ? 'file' : '';
  }

  /**
   * Gets the edge kind for a field reference.
   *
   * @param string $field_type
   *   The source field type ID.
   * @param string $target_type
   *   The target entity type ID.
   *
   * @return string
   *   The graph edge kind.
   */
  private function edgeKind(string $field_type, string $target_type): string {
    if ($target_type === 'taxonomy_term') {
      return 'taxonomy';
    }
    if (in_array($field_type, ['file', 'image'], TRUE)) {
      return $field_type;
    }
    return 'entity_reference';
  }

  /**
   * Gets a target revision identifier when one is available.
   *
   * @param mixed $item
   *   The field item being inspected.
   * @param \Drupal\Core\Entity\EntityInterface|null $target
   *   The loaded target entity, if the field API resolved it.
   *
   * @return string|null
   *   The target revision ID, or NULL when no revision is available.
   */
  private function targetRevisionId(mixed $item, ?EntityInterface $target): ?string {
    if (isset($item->target_revision_id) && $item->target_revision_id !== NULL) {
      return (string) $item->target_revision_id;
    }
    if ($target && method_exists($target, 'getRevisionId') && $target->getRevisionId() !== NULL) {
      return (string) $target->getRevisionId();
    }
    return NULL;
  }

}
