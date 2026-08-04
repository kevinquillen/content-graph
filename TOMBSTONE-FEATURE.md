# Propagating deletions between environments

Working document for `feat/delete-push`. Records what already exists, what
is being built, and the decisions behind it.

The module promotes content that is present. It has never told a target
that something is gone. This is that feature.

## What already exists

More than expected, which changes where the work starts.

**Tombstones are already recorded.** `GraphIndexer::deleteEntity()` does
not remove the projection row. It sets `deleted = 1` and stamps
`updated_at` with the deletion time, keeping `content_hash`, `label`,
`bundle` and `drupal_id`. So the source site already knows what was
deleted, when, and what its content looked like immediately before.

**Tombstones are deliberately invisible to the packager.**
`GraphTraversal` filters `deleted = 0` in four places (lines 124, 138,
190, 204). It also already distinguishes the two cases at lines 296-303,
reporting a `missing` entry with reason `deleted` rather than `missing`.

**The divergence check exists.** `ImportLogInterface::getLastImportedHash()`
already backs `PlanItemStatus::Conflict`. The same call answers "has the
target changed since we last imported it" for a deletion, so refusing to
delete independently-edited content needs no new mechanism.

**Two-phase approval exists**, as the plan/apply split, and
`content_graph_import_log` is the audit trail.

**Rollback is half-solved.** The applier runs inside a transaction, so
database deletions roll back. File removal does not, but that is the
problem already solved for assets in `6cdcd76`: move the bytes aside,
restore on rollback, discard on commit. `AssetApplyResult::replacedBackupPath`
and `ImportApplier::cleanupAssets()` are the pattern to reuse.

## Unpublishing already works, and that matters

A common recommendation is to implement remote unpublish first as the safe
version of delete. **That already works with no new code.** `status` is not
in `ContentEntitySerializer::STRIPPED_ITEM_KEYS` (which holds only
`target_id`, `target_revision_id` and `processed`), and the serializer
walks every non-computed field definition. Unpublish on the source, push,
and `status = 0` travels as an ordinary field update.

So the question is not "unpublish or delete first". It is whether hard
delete earns its risk at all, given a reversible path already ships. This
document assumes the answer is "sometimes, for some entity types, opted
into deliberately".

## Design decisions

### Deletion is opt-in at three separate levels

1. The operator asks for it, via `--include-deletes`. A normal push never
   carries tombstones.
2. The target decides what a tombstone means, per entity type: `ignore`,
   `unpublish`, or `delete`. Default `ignore`, so a target that has not
   opted in is unaffected by a package that carries deletions.
3. Hard delete requires the entity type to be explicitly allowlisted.

### The deletion policy is separate config from the indexing scope

`content_graph.settings` already has `disabled_entity_types`, but that
answers "is this graphed". Reusing it would mean switching off indexing
silently changed deletion behaviour, which is two unrelated decisions
sharing one switch. Deletion policy gets its own config.

### The source cannot see what the target references

This is the central hazard, and it is why deletion is harder than
creation rather than merely more final.

Drupal does not clean up references when an entity is deleted. Core's
`taxonomy_term_delete` hook only clears `taxonomy_index`, a denormalized
lookup table; entity reference field values keep a `target_id` pointing at
an entity that no longer resolves. Formatters skip the missing target
silently, so content loses a tag or a relation with no error raised
anywhere. On the project this was written against there are 39,296 term
references, so the blast radius of one wrong deletion is large and quiet.

The asymmetry is what makes it dangerous. A source site deleting a term
can only see the references *its own* graph knows about. Production holds
content the source has never had, and the source's projection of
production is stale by definition. So:

- Local deletes term X.
- Local's graph shows three referencing nodes, all also being promoted.
  Every source-side check passes.
- Production has four hundred referencing nodes the source never saw.
- The deletion applies and four hundred nodes quietly lose the term.

**Therefore the reference check must run on the target, at plan time, not
on the source at package time.** The package carries a tombstone; the
target decides whether it can honour it. This is the guardrail with the
most value in the whole feature, and it is one stock Drupal cannot offer,
because answering "what still points at this" in one query is exactly what
the edge table is for.

### Direction matters, not just entity type

Related but separate. Taxonomy terms on this project are authored on
production and pulled downward so IDs never diverge. That convention is
about creation; for deletion the risk is the asymmetry above, which points
the same way: deletions travelling upward are the dangerous direction,
because that is the direction where the target knows more than the source.
The gate has to be expressible per environment, not only per entity type.

## Risks being designed against

Hard deletion interacts badly with production owning things the source
never sees: comments, menu links, redirects, aliases, search index
entries, analytics references, commerce records, and manually created
content pointing at the entity. The reference check catches the subset
visible in the graph. Everything else is why the default is `ignore` and
why unpublish is the recommended target action.

Bulk promotion raises the same concerns at volume: a stale projection
packages stale state, and conflicts that are manageable one at a time
become an operational problem in the hundreds. Deletion makes that worse,
not better, so bulk plus deletes should stay behind an explicit and
separate opt-in.

## Plan

- [x] **1. Deletion policy config.** Per entity type: `ignore` (default),
      `unpublish`, `delete`. Own config object (`content_graph.deletions`),
      own schema. `DeletionPolicy` enum plus `DeletionPolicyResolver`.
      Hard delete is gated twice: the policy must say `delete` *and* the
      type must be in `allow_hard_delete`, which ships empty. Asking for
      `delete` without the allowlist downgrades to `unpublish` rather than
      refusing, since the safe half of the operator's intent can still be
      honoured. An unrecognised policy name resolves to `ignore`, so a
      typo leaves a target inert instead of destructive.
- [ ] **2. Tombstone query.** Read `deleted = 1` rows from the projection,
      with their last known hash and deletion time.
- [ ] **3. Tombstone manifest.** A `deletions.json` in the package,
      written only under `--include-deletes`, carrying entity type, uuid,
      prior hash, deletion time and source package uuid.
- [ ] **4. Manifest validation**, alongside the `assets.json` rules.
- [ ] **5. Plan statuses.** Delete, and blocking variants for the two
      refusals: target diverged since last import, and target content
      still references it.
- [ ] **6. Apply.** Honour the per-type policy. Unpublish is a field
      write; hard delete needs the file-restore treatment for rollback.
- [ ] **7. Audit.** Record label, uuid, local ID, prior hash, operator,
      source site and package uuid for every deletion applied.

## Log

- 2026-08-04: branch opened. Existing primitives surveyed, above.
- 2026-08-04: step 1 done. Config, enum, resolver, 7 unit tests, both
  gates flip-tested. Corrected the "direction matters" reasoning after
  working through why a term cannot simply be deleted upward: the real
  hazard is that the source cannot see the target's references, not ID
  divergence, which is what forces the reference check onto the target at
  plan time. Measured 39,296 term references on the reference project.
  Next: step 2, the tombstone query.
