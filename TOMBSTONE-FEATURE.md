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

**Drupal has no referential integrity on entity references, for any
entity type.** This is not a taxonomy quirk. Deleting a node, media item,
file, user or block leaves every reference to it dangling exactly the
same way: the field item keeps a `target_id` that no longer resolves, and
the formatter skips it silently, so content loses a relation with no error
raised anywhere.

Core's `taxonomy_term_delete` only clears `taxonomy_index`, a
denormalized lookup table. The modules that do implement `entity_delete`
handle their own concerns and none of them touch incoming references:
Layout Builder removes the inline blocks a deleted host *owned*,
`editor` adjusts file usage, `workspaces` and `content_moderation` track
their own state. Composite relationships cascade parent to child, which
is the opposite direction and no help here.

Measured on the reference project, incoming references by target type:

| Target type | References | Distinct targets | Worst single | Average |
| --- | --- | --- | --- | --- |
| `node` | 43,018 | 91 | 1,702 | **473** |
| `taxonomy_term` | 39,286 | 796 | 1,594 | 49 |
| `file` | 10,512 | 5,257 | 4,641 | 2 |
| `user` | 7,429 | 44 | 4,338 | 169 |
| `media` | 3,642 | 2,240 | 77 | 2 |
| `block_content` | 32 | 21 | 2 | 2 |

Nodes are the most dangerous thing to delete, not terms. Their references
concentrate on few targets, so an average node deletion strands roughly
473 references and the worst strands 1,702. Terms average 49. Any
per-entity-type intuition about "which deletions are risky" should come
from this shape rather than from how numerous the entities are.

The asymmetry is what makes it dangerous. A source site deleting anything
can only see the references *its own* graph knows about. Production holds
content the source has never had, and the source's projection of
production is stale by definition. So:

- Local deletes entity X.
- Local's graph shows three referencing entities, all also being promoted.
  Every source-side check passes.
- Production has four hundred referrers the source never saw.
- The deletion applies and four hundred pieces of content quietly lose
  the reference.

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

## The design changed: Trash replaces most of this

On 2026-08-05 the approach changed from building a tombstone format to
depending on the Trash contrib module. Almost everything below the line
was made unnecessary by that, and the parts that remain are smaller.

### Why

Trash implements soft deletion as a `deleted` timestamp base field and
leaves the entity in place. That single fact dissolves the central
problem, which was that a deleted entity is gone and therefore cannot be
packaged. With Trash it is still there:

- Still in the projection, so still traversable and packageable.
- Still serializable, and the `deleted` timestamp travels as an ordinary
  field value. Verified: the serializer emits
  `"deleted": [{"value": "1785936028"}]`.
- Applies on the target through the normal create/update path.

So deletion stops being an event needing its own format, manifest,
validation, plan statuses, applier and audit trail, and becomes state that
the existing machinery already carries.

It also changes the blast radius of every bug in this feature, including
the ones not yet found. With hard delete, a mistake in the packager,
planner or applier destroys content. With Trash the same mistake is
recoverable from a UI. That is a better property than any guardrail that
could be written for it.

### What was built

- `TrashAwareLoader`, wired into `UuidEntityMatcher` and
  `GraphAccessWrapper::preloadEntities()`.
- Trash as a hard dependency of `content_graph_remote` and
  `content_graph_staging`.
- `TrashIntegrationTest`, three kernel tests, flip-tested.

The loader exists because of the one real obstacle. Trash's storage
handler adds `WHERE deleted IS NULL` to every query, so a trashed entity
is invisible to `loadByProperties()`. Correct for a site, wrong for the
matcher: it asks "does the target already have this uuid", and answering
"no" for something merely trashed makes the planner plan a Create that
then collides with the ID the trashed row still holds. Trash's own
`executeInTrashContext('ignore', ...)` is the supported way to see them,
so nothing here reimplements or defeats its query alteration.

### Where the dependency sits, and why not on content_graph

Required by the two promotion modules, not by `content_graph` itself. The
projection, packaging and query surfaces work fine on a site that never
deletes anything, and forcing a contrib dependency on every consumer to
serve promotion is the wrong trade. Requiring it on the promotion modules
gets the property that matters: no site can install promotion and then
silently ignore deletions, because the target always understands a soft
delete.

`TrashAwareLoader` therefore still degrades to a pass-through when Trash
is absent. That is not a "without Trash" deletion mode, which does not
exist; it is that `content_graph` alone is a legitimate installation and
the matcher and access filter run there too.

## What is left

- [ ] **Round-trip test through an actual package.** The pieces are
      verified separately: the timestamp serializes, the matcher resolves
      a trashed entity. Nothing yet asserts trash-on-source then
      push-then-apply leaves the target trashed. This is the one that
      proves the feature.
- [ ] **Decide whether restore propagates.** Restoring clears the
      timestamp, which is also just a field value, so it should travel the
      same way. Worth confirming rather than assuming, since `NULL` and
      "absent" are easy to conflate in the applier.
- [ ] **Trash config must match on both ends.** `trash.settings`
      `enabled_entity_types` decides which types get the `deleted` field.
      A source with nodes enabled and a target without produces a package
      carrying a field the target does not have. `StructuralPreflight`
      already catches this and blocks with a `missing_field` finding,
      which is the right outcome, but the message names the field rather
      than saying "enable Trash for nodes on the target". Worth improving,
      since it is the mismatch people will actually hit.
- [ ] **Purge does not propagate, and should not.** Emptying the trash
      fires a real `entity_delete`, which is the original problem again.
      Purge is a deliberate per-environment admin action, which is exactly
      where deletion belongs. Document it rather than build it.
- [ ] **Decide the fate of `content_graph.deletions` config.** The
      `DeletionPolicy` enum and resolver from `65fc123` predate this
      design and now have no caller. Either delete them or repurpose them
      to gate whether a target honours an incoming trash state at all.
      Leaving them as-is is the worst option: config that implies a
      capability nothing implements.
- [ ] **Note on `setInternal(TRUE)`.** Trash marks `deleted` internal,
      meaning not part of its public API. Propagating it is deliberate and
      defensible, since it is the actual state, but a future Trash version
      could change the storage without considering this use. Worth a test
      that fails loudly if the field disappears.

## Superseded

The plan below was written before the Trash decision and is kept for the
reasoning, not as work to do. Steps 2 through 7 are replaced by Trash.
Step 1 was built and is now the open question above.

- ~~2. Tombstone query~~ Trash keeps the entity; nothing to query.
- ~~3. Tombstone manifest~~ The timestamp is a field value.
- ~~4. Manifest validation~~ No manifest.
- ~~5. Plan statuses~~ Ordinary create/update.
- ~~6. Apply~~ Ordinary field write.
- ~~7. Audit~~ The import log already records it.

## Log

- 2026-08-04: branch opened. Existing primitives surveyed.
- 2026-08-04: generalised the reference hazard beyond taxonomy. Drupal has
  no referential integrity on entity references for any type, and measured
  blast radius puts node at ~473 references on average against taxonomy's
  49.
- 2026-08-04: step 1 done. Deletion policy config, enum, resolver.
- 2026-08-05: pivoted to Trash. Spiked it: the projection row survives a
  trash, the `deleted` timestamp serializes, and `loadByProperties()`
  hides trashed entities while `executeInTrashContext('ignore')` does not.
  Built the loader, wired both call sites, made Trash a hard dependency of
  the promotion modules.
- 2026-08-05: found and fixed an unrelated regression on the way. The
  Neo4j and ArangoDB client factories had been changed to return NULL when
  unconfigured, and a Symfony service cannot be NULL: Drush's
  ReverseContainer walks constructor arguments, so every Drush command on
  the site failed, including `pm:install`. It surfaced as "Trash will not
  install". Fixed with null-object classes.
