<?php

declare(strict_types=1);

namespace Drupal\content_graph\Plugin\ContentGraphProvider;

use Drupal\content_graph\Text\RichTextEmbedWalkerInterface;
use Drupal\content_graph\Attribute\ContentGraphProvider;
use Drupal\content_graph\Field\FieldTypeClassifier;
use Drupal\content_graph\Package\ContentEntitySerializerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides graph support for any content entity no other provider claims.
 *
 * Subclasses keep this constructor and take any extra services in their
 * own create(), so the create() here can build any of them.
 *
 * @phpstan-consistent-constructor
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
   * @param \Drupal\content_graph\Text\RichTextEmbedWalkerInterface|null $richTextEmbedWalker
   *   Walks `<drupal-media>` / `<drupal-entity>` HTML embeds inside
   *   rich-text field values so the closure walker pulls embedded
   *   entities into the export. Optional for backward compatibility
   *   with out-of-tree subclasses that override the constructor;
   *   when NULL, rich-text embed discovery is a no-op for that
   *   provider's entities. The container injects the real service
   *   into providers that use the inherited create() factory.
   * @param \Drupal\content_graph\Field\FieldTypeClassifier|null $fieldTypeClassifier
   *   Classifies field types into their canonical reference shape. Optional
   *   for backward compatibility with out-of-tree subclasses; when NULL the
   *   provider falls back to a hardcoded field type list.
   * @param \Drupal\Core\Path\PathValidatorInterface|null $pathValidator
   *   Resolves the path in an `internal:` link URI to the route it names,
   *   so a link stored as a path still yields an edge. Optional on the same
   *   backward-compatibility grounds as the two above; when NULL only
   *   `entity:` link URIs are followed.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ContentEntitySerializerInterface $packageSerializer,
    protected ?RichTextEmbedWalkerInterface $richTextEmbedWalker = NULL,
    protected ?FieldTypeClassifier $fieldTypeClassifier = NULL,
    protected ?PathValidatorInterface $pathValidator = NULL,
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
      $container->get(RichTextEmbedWalkerInterface::class),
      $container->get(FieldTypeClassifier::class),
      $container->get('path.validator'),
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
   * Every field except the ones whose values are local to one site.
   * Specialized providers that strip volatile or sensitive fields from
   * the package payload (UserProvider and friends) override this to keep
   * the hash narrowed to the same field set.
   *
   * The content_hash exists to answer "is the target's copy of this
   * entity the same content as the package's copy", so it must not
   * include values that differ between two sites holding identical
   * content. Serial IDs and revision IDs come from per-site sequences,
   * and `changed` / revision metadata move every time either site
   * saves. Hashing those made the target's hash diverge from the
   * source's the instant an import landed, so the very next push of
   * the same entity planned as a false `conflict` and aborted the
   * whole apply.
   */
  public function hashableFields(EntityInterface $entity): ?array {
    if (!$entity instanceof ContentEntityInterface) {
      return NULL;
    }
    $excluded = $this->siteLocalFieldNames($entity);
    $hashable = [];
    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if (isset($excluded[$field_name]) || $definition->getType() === 'changed') {
        continue;
      }
      $hashable[] = $field_name;
    }
    return $hashable;
  }

  /**
   * Field names whose values are meaningful only on the site that holds them.
   *
   * Derived from the entity type definition rather than hardcoded, so
   * custom entity types with different key names are covered too.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity being indexed.
   *
   * @return array<string, true>
   *   Excluded field names, as a set for O(1) lookup.
   */
  private function siteLocalFieldNames(ContentEntityInterface $entity): array {
    $definition = $entity->getEntityType();
    $names = [
      $definition->getKey('id'),
      $definition->getKey('revision'),
      $definition->getKey('revision_translation_affected'),
      ...array_values($definition->getRevisionMetadataKeys()),
    ];
    $excluded = [];
    foreach ($names as $name) {
      if (is_string($name) && $name !== '') {
        $excluded[$name] = TRUE;
      }
    }
    return $excluded;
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
      // Classify the field type via inheritance — catches custom field
      // types like Site Studio's cohesion_entity_reference_revisions
      // that extend Drupal's EntityReferenceRevisionsItem. The
      // canonical type drives the edge_kind mapping; the raw
      // $field_type goes into the edge row for diagnostics.
      $canonical = $this->canonicalReferenceType($field_type);
      if ($canonical !== NULL) {
        foreach ($this->discoverReferenceEdges($entity, $field_name, $definition, $canonical, $source_revision_id) as $edge) {
          $edges[] = $edge;
        }
        continue;
      }
      if ($field_type === 'link') {
        foreach ($this->discoverLinkEdges($entity, $field_name, $definition, $source_revision_id) as $edge) {
          $edges[] = $edge;
        }
        continue;
      }
      if ($this->richTextEmbedWalker !== NULL && in_array($field_type, [
        'text',
        'text_long',
        'text_with_summary',
        'string_long',
      ], TRUE)) {
        foreach ($this->discoverRichTextEmbedEdges($entity, $field_name, $definition, $field_type, $source_revision_id) as $edge) {
          $edges[] = $edge;
        }
      }
    }
    usort($edges, fn (array $a, array $b): int => [$a['field_name'], $a['delta']] <=> [$b['field_name'], $b['delta']]);
    return $edges;
  }

  /**
   * Builds edges for HTML embeds found inside rich-text field values.
   *
   * Handles `<drupal-media>` and `<drupal-entity>` embeds.
   *
   * Each text-shaped field item is scanned via the injected
   * RichTextEmbedWalker. Both the `value` and any `summary` column
   * (for text_with_summary) are walked. Found embeds resolve to
   * their local entity via the entity_type+uuid pair, then emit one
   * edge per (item delta, embed offset) — same shape the closure
   * walker uses for any other reference.
   *
   * `data-entity-uuid` is already a UUID, so no rewriting is needed
   * (unlike Canvas's `target_id` references). The reference travels
   * verbatim inside the HTML; the closure walker just needs to
   * KNOW it's there so the embedded entity ships in the package.
   *
   * @return list<array<string, mixed>>
   *   A list of edge descriptors, one per discovered embed.
   */
  private function discoverRichTextEmbedEdges(
    ContentEntityInterface $entity,
    string $field_name,
    FieldDefinitionInterface $definition,
    string $field_type,
    int|string|null $source_revision_id,
  ): array {
    $edges = [];
    foreach ($entity->get($field_name) as $delta => $item) {
      $itemValues = $item->getValue();
      $sources = [];
      if (isset($itemValues['value']) && is_string($itemValues['value'])) {
        $sources[] = $itemValues['value'];
      }
      if (isset($itemValues['summary']) && is_string($itemValues['summary'])) {
        $sources[] = $itemValues['summary'];
      }
      // string_long is single-value: getValue() returns ['value' => '...'].
      // text / text_long / text_with_summary same shape per item.
      if ($sources === []) {
        continue;
      }
      $offset = 0;
      foreach ($sources as $html) {
        foreach ($this->richTextEmbedWalker->extractEmbeds($html) as $embed) {
          $targetId = $this->resolveLocalIdByUuid($embed['entity_type'], $embed['uuid']);
          $edges[] = [
            'source_entity_type' => $entity->getEntityTypeId(),
            'source_uuid' => (string) $entity->uuid(),
            'source_revision_id' => $source_revision_id !== NULL ? (string) $source_revision_id : NULL,
            'source_langcode' => $entity->language()->getId(),
            'field_name' => $field_name,
            'field_type' => $field_type,
            // Mash item delta + per-item offset so concurrent embeds
            // in one item don't collide on (field_name, delta).
            'delta' => (int) $delta * 1000 + $offset,
            'target_entity_type' => $embed['entity_type'],
            'target_uuid' => $embed['uuid'],
            'target_id' => $targetId,
            'target_revision_id' => NULL,
            'edge_kind' => 'rich_text_embed',
            'required' => $definition->isRequired() ? 1 : 0,
          ];
          $offset++;
        }
      }
    }
    return $edges;
  }

  /**
   * Resolves a UUID-shaped reference to a local id, or NULL.
   *
   * Walker-discovered embeds carry the canonical UUID; resolving
   * to local id is convenience for downstream callers that prefer
   * target_id. The closure walker uses UUID as the primary key,
   * so a missing local resolution doesn't break anything — it
   * just leaves target_id NULL.
   */
  private function resolveLocalIdByUuid(string $entityType, string $uuid): ?string {
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      return NULL;
    }
    $matches = $this->entityTypeManager->getStorage($entityType)
      ->loadByProperties(['uuid' => $uuid]);
    $entity = $matches !== [] ? reset($matches) : NULL;
    return $entity instanceof EntityInterface ? (string) $entity->id() : NULL;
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
   * Link items naming something outside the graph (http://, mailto:, tel:)
   * are ignored because they are not dependencies.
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
      $resolved = $this->resolveLinkTarget($uri);
      if ($resolved === NULL) {
        continue;
      }
      [$target_type, $target_id] = $resolved;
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
   * Resolves a link URI to the entity type and ID it targets.
   *
   * Two URI forms name a local entity unambiguously and both are treated
   * as real dependencies.
   *
   * `entity:node/12` carries the type and ID directly, so it is parsed.
   *
   * `internal:/node/12` carries a path instead, which is why it was
   * previously skipped. Parsing the path by hand would be wrong: the first
   * segment is the entity type for `/node/12` and `/media/4` but not for
   * `/taxonomy/term/5`, and it is not a type at all for an aliased path.
   * Handing it to the router resolves all three correctly, including
   * inbound path processing, so an alias resolves to the entity it names.
   *
   * A path the router cannot match, such as a link to a since-deleted
   * node, yields no edge. That is deliberate: an unresolvable path is not
   * a dependency anything can act on.
   *
   * Everything else (http, mailto, tel, route:, `<front>`) names something
   * outside the graph and yields NULL.
   *
   * @param string $uri
   *   The raw link field URI.
   *
   * @return array{0: string, 1: string}|null
   *   The target entity type ID and raw entity ID, or NULL when the URI
   *   does not name a resolvable local entity.
   */
  private function resolveLinkTarget(string $uri): ?array {
    if (str_starts_with($uri, 'entity:')) {
      $rest = substr($uri, strlen('entity:'));
      $slash = strpos($rest, '/');
      if ($slash === FALSE) {
        return NULL;
      }
      $target_type = substr($rest, 0, $slash);
      $target_id = strtok(substr($rest, $slash + 1), '?#');
      if ($target_type === '' || $target_id === '' || $target_id === FALSE) {
        return NULL;
      }
      return $this->entityTypeManager->hasDefinition($target_type)
        ? [$target_type, $target_id]
        : NULL;
    }

    if (!str_starts_with($uri, 'internal:') || $this->pathValidator === NULL) {
      return NULL;
    }
    $path = substr($uri, strlen('internal:'));
    if ($path === '' || $path === '/') {
      return NULL;
    }
    $url = $this->pathValidator->getUrlIfValidWithoutAccessCheck($path);
    if (!$url instanceof Url || !$url->isRouted()) {
      return NULL;
    }
    // Entity routes name their upcast parameter after the entity type, so
    // the first parameter matching a known type is the target. Routes with
    // no entity parameter, `<front>` among them, fall through to NULL.
    foreach ($url->getRouteParameters() as $name => $value) {
      if (!is_scalar($value) || (string) $value === '') {
        continue;
      }
      if ($this->entityTypeManager->hasDefinition($name)) {
        return [$name, (string) $value];
      }
    }
    return NULL;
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
   * Returns the canonical reference shape for a field type ID.
   *
   * Returns NULL when the field isn't reference-like. Prefers the
   * FieldTypeClassifier when injected (catches custom
   * types via class inheritance — Site Studio's
   * `cohesion_entity_reference_revisions` is the motivating case).
   * Falls back to the legacy hardcoded list when no classifier is
   * present, keeping out-of-tree subclasses that override the
   * constructor working.
   */
  private function canonicalReferenceType(string $fieldType): ?string {
    if ($this->fieldTypeClassifier !== NULL) {
      return $this->fieldTypeClassifier->classify($fieldType);
    }
    return in_array($fieldType, ['entity_reference', 'entity_reference_revisions', 'file', 'image'], TRUE)
      ? $fieldType
      : NULL;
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
