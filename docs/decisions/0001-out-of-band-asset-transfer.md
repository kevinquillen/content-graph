# Decision 0001: Asset bytes transfer out-of-band

**Status:** accepted
**Date:** 2026-05-28
**Owner:** content_graph maintainers

## Context

Promotion packages currently include asset bytes (file_managed binary
content) inline in the zip. That's simple — single transport, one
artifact — but bounds the practical payload size to whatever PHP /
nginx / load-balancer / CDN body caps allow. The async pipeline plan
proposed a 200MB hard cap; at that ceiling a single 4K hero video or
a media-heavy landing page can hit the limit on its own.

Three asset-handling architectures were considered for the async
pipeline:

- **(A) Assets in the zip.** Current behavior. Simple but caps payload.
- **(B) Assets out-of-band (chosen).** Zip carries only asset metadata
  (URI, sha256, size, mime). Asset bytes transfer separately via
  rsync / S3 sync / CDN replication / customer-chosen mechanism.
- **(C) Hybrid.** Small assets inline; large assets sidecar.

## Decision

Async imports adopt **option B**: asset bytes do not travel in the
package zip. The package serializer emits metadata only; the apply
side verifies the asset exists on the target filesystem and matches
the recorded sha256 before binding the File entity. Operators are
responsible for keeping their asset stores in sync — most enterprise
Drupal deployments already do this via rsync, AWS S3 sync, Acquia's
filesystem replication, or Pantheon's media tools.

## Why

- **Payload size becomes asset-independent.** The async POST is small
  and fast regardless of what the editor selected. A "Send to Staging"
  push of a media-heavy landing page is the same network footprint as
  a text-only article.
- **Resumable / chunked uploads become unnecessary.** Single POST
  handles every realistic content payload (well under 5MB typical,
  bounded by entity count rather than asset weight).
- **Aligns with enterprise CMS norms.** Optimizely Content Management,
  Sitecore XP, and Acquia's Content Hub all separate content payloads
  from asset bytes. Operators expect this shape.
- **Reduces blast radius.** Asset corruption on transfer is detected
  separately from content corruption — sha256 verification happens at
  the file level, not buried in the package validator.

## Tradeoffs

- **Ops complexity moves up the stack.** Operators must run asset
  sync as a separate step. For self-hosted Drupal teams who don't
  already replicate filesystems between environments, this is new
  work. Documentation has to cover it explicitly.
- **Apply can fail when assets are missing on target.** The
  EntityApplier surfaces a missing-asset warning per File entity and
  either skips the reference or aborts depending on policy. Failure
  mode is observable but it IS a failure mode that didn't exist
  under option A.
- **First-time setup friction.** A new staging environment with an
  empty media store can't receive a content push until assets are
  seeded once. We mitigate via a one-shot `cgxp --include-assets`
  flag for bootstrapping; routine pushes default to metadata-only.

## Implementation impact

Phase 1 (the job store) is unaffected — the store doesn't care about
asset strategy.

Phases 2+ change shape:

- **Package writer**: `AssetCollector` gains a `metadata_only` mode
  that emits manifest entries but skips the binary inclusion. Default
  on for async-targeted exports.
- **Package validator**: pre-apply check that referenced assets exist
  on target. Returns missing_assets in the structural preflight; can
  abort or warn based on per-job config.
- **Entity applier**: file-entity binding verifies sha256 of the
  on-disk asset against the packaged hash before save. Mismatch
  aborts the entity's apply with `asset_integrity_failed`.
- **Docs**: README adds an "Asset sync" section explaining the
  expected operator pattern (rsync example, S3 sync example, Acquia
  / Pantheon native tooling).

## Reversibility

This decision is reversible per-export. The package format already
supports `assets` entries with optional `inline_bytes`; option B is
a runtime default, not a format change. If a customer truly needs
inline assets for one specific export (small media library bootstrap,
say), `cgxp --include-assets` overrides the default.

## Out of scope

- **Cross-environment asset replication tooling.** This is the
  operator's existing infrastructure (rsync, S3, etc.). We document
  what we expect; we don't ship replication.
- **Asset transfer audit log.** The asset store is the source of
  truth for "is this file present?" Drupal's File entity audit (when
  enabled) covers binding lifecycle; bytes are the filesystem's
  problem.
