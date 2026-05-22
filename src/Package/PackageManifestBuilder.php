<?php

declare(strict_types=1);

namespace Drupal\content_graph\Package;

/**
 * Default manifest builder for promotion packages.
 */
final readonly class PackageManifestBuilder implements PackageManifestBuilderInterface {

  /**
   * Module schema version. Bump alongside breaking format changes.
   *
   * The schema string is also embedded in entity payloads
   * (ContentEntitySerializer::SCHEMA) so packages reject targets too old
   * to understand them.
   */
  public const PACKAGE_SCHEMA_VERSION = 1;

  /**
   * {@inheritdoc}
   */
  public function build(
    string $packageUuid,
    array $roots,
    array $requires,
    int $entityCount,
    int $edgeCount,
    int $assetCount,
    int $createdTimestamp,
    ?string $createdByUuid,
    string $sourceSiteUuid,
    ?string $sourceBaseUrl,
    array $warnings,
  ): array {
    return [
      'schema' => self::SCHEMA,
      'schema_version' => self::PACKAGE_SCHEMA_VERSION,
      'package_uuid' => $packageUuid,
      'source_site_uuid' => $sourceSiteUuid,
      'source_base_url' => $sourceBaseUrl,
      'created' => $createdTimestamp,
      'created_by_uuid' => $createdByUuid,
      'roots' => array_values($roots),
      'counts' => [
        'entities' => $entityCount,
        'edges' => $edgeCount,
        'assets' => $assetCount,
      ],
      'hash_algorithm' => 'sha256',
      'requires' => $requires,
      'warnings' => array_values($warnings),
    ];
  }

}
