# Decision 0005: Deletion promotes as Trash state, not as tombstones

**Status:** accepted
**Date:** 2026-08-06
**Owner:** content_graph maintainers
**Affects:** `content_graph`, and `content_graph_remote` /
`content_graph_staging` via a hard dependency on `trash`

## Context

The module promoted content that was present. It had never told a
target that something was gone. Every other promotion is idempotent —
push again and the target converges — but deletion is not, and the
source cannot see what the target references.

That last point is the central hazard and it is not a taxonomy quirk.
**Drupal has no referential integrity on entity references, for any
entity type.** Deleting a node, media item, file, user or block leaves
every reference to it dangling the same way: the field item keeps a
`target_id` that no longer resolves, and the formatter skips it
silently, so content loses a relation with no error raised anywhere.
Core's `taxonomy_term_delete` only clears `taxonomy_index`, a
denormalized lookup table; the modules that implement `entity_delete`
handle their own concerns and none touch incoming references.

Measured on the reference project, incoming references by target type:

| Target type | References | Distinct targets | Worst single | Average |
| --- | --- | --- | --- | --- |
| `node` | 43,018 | 91 | 1,702 | **473** |
| `taxonomy_term` | 39,286 | 796 | 1,594 | 49 |
| `file` | 10,512 | 5,257 | 4,641 | 2 |
| `user` | 7,429 | 44 | 4,338 | 169 |
| `media` | 3,642 | 2,240 | 77 | 2 |
| `block_content` | 32 | 21 | 2 | 2 |

Nodes are the most dangerous thing to delete, not terms: their
references concentrate on few targets, so an average node deletion
strands roughly 473 references.

The asymmetry compounds it. A source deleting anything can only see
the references *its own* graph knows about. Production holds content
the source has never had, and the source's projection of production is
stale by definition.

## Decision Drivers

- Deletion is the one promotion that cannot be undone by pushing again.
- The source cannot enumerate what the target references.
- A deleted entity is gone, and therefore cannot be packaged — the
  original blocker for the whole feature.
- Every bug in this area should be recoverable rather than destructive.

## Considered Options

### A. Tombstone format (rejected)

A `deleted` flag on the projection row, surfaced through a dedicated
tombstone query, a tombstone manifest in the package, manifest
validation, new plan statuses, a destructive apply path, and its own
audit trail.

**Why not?** It is a parallel promotion pipeline built solely to carry
an absence, and every stage of it can be wrong in a way that destroys
content. It also requires a target-side policy to decide what a
tombstone *means* (ignore / unpublish / delete), which is more config
implying more capability. Most of it was designed and partially built
before being abandoned; the working document that tracked it was
removed once this ADR superseded it, and is recoverable from history.

### B. Unpublish only (rejected as the whole answer)

`status` is not stripped by the serializer, so unpublishing on the
source and pushing already works with no new code.

**Why not?** It is genuinely useful and remains the recommended
operator action, but it does not model deletion. An unpublished entity
is still in every listing an editor sees and still occupies its slug.
Sites that delete need deletion to travel. Note also that "unpublish"
cannot be implemented as `status = 0` generically: only node,
taxonomy_term, media and block_content are publishable, while `user`
and `file` carry a `status` base field meaning *blocked* and
*temporary* respectively — and file's cron hook garbage-collects
temporary files. The correct test is `EntityPublishedInterface`.

### C. Depend on the Trash module (chosen)

Trash implements soft deletion as a `deleted` timestamp base field and
leaves the entity in place.

## Decision

Deletion promotes as **state on an entity that still exists**, by
depending on [Trash](https://www.drupal.org/project/trash).

The entity remains in the projection, remains traversable and
packageable, and the `deleted` timestamp travels as an ordinary field
value through the existing create/update path. There is no tombstone
format, no deletion manifest, no destructive apply path, and no
target-side deletion policy.

Trash is a hard dependency of `content_graph_remote` and
`content_graph_staging`, **not** of `content_graph` itself. The
projection, packaging and query surfaces work fine on a site that never
deletes anything, and forcing a contrib dependency on every consumer to
serve promotion is the wrong trade. Requiring it on the promotion
modules gets the property that matters: no site can install promotion
and then silently ignore incoming deletions.

The dependency is `trash:trash (>=3.1.0)`. Trash 3.1 trashes per
translation and passes the affected langcodes to its handlers and hooks
as a required argument, which the applier invokes directly. Against
3.0.x the calls do not match, so promotion targets the current stable
release rather than straddling both.

## Consequences

### Positive

- Deletion stops being an event needing its own format and becomes
  state the existing machinery already carries.
- The blast radius of every bug in this feature, **including the ones
  not yet found**, drops from "content destroyed" to "content
  recoverable from a UI". That is a better property than any guardrail
  that could have been written for the tombstone design.
- Restore propagates by the same route as deletion.

### Negative

- A contrib dependency on the promotion path, with its own release
  cadence and its own opinions.
- `deleted` is marked `setInternal(TRUE)` by Trash, meaning not part of
  its public API. Reading and writing it is a deliberate bet on an
  internal detail: it is the actual state, and no public accessor
  preserves the source site's timestamp.
- Both environments must enable Trash for the same entity types or the
  package carries a field the target cannot store.

### Neutral

- Purge does not propagate and deliberately will not. Emptying the bin
  fires a real `entity_delete`, which is the original problem again.
  Purge stays a per-environment admin action taken by someone looking
  at that environment.
- `content_graph.deletions` (the `DeletionPolicy` enum and resolver)
  was removed. Trash is the central bus for what a deletion means; the
  target's real gate is `trash.settings`.

### Future Work

- A target-side reference check at plan time was designed as the
  headline guardrail and is **not built, and probably not needed**. It
  answered a hazard specific to hard deletion: a `target_id` left
  pointing at nothing, permanently, with no error raised. Soft deletion
  does not produce that. The entity still exists, the row is still
  there, and the reference resolves to something Trash's storage
  filters out of the load — so the referring content stops rendering
  the relation and starts again when the entity is restored.

  That is the same shape as unpublishing a node twenty others
  reference, which sites do routinely without a preflight check. The
  measured blast radius above justified rejecting hard delete; it does
  not carry over to the design that shipped. If the check is ever
  built, it should be for a *purge* workflow, where the hazard is real
  again — and purge is deliberately per-environment.

## Implementation Notes

Four things were not obvious and cost time:

- **Trash's storage handler adds `WHERE deleted IS NULL` to every
  query**, so a trashed entity is invisible to `loadByProperties()`.
  Correct for a site, wrong for the matcher, which asks "does the
  target already have this uuid" and would answer no — making the
  planner plan a Create that collides with the ID the trashed row still
  holds. `TrashAwareLoader` uses Trash's own
  `executeInTrashContext('ignore', …)`; nothing reimplements or defeats
  the query alteration.
- **Writing the field is not enough.** A local soft delete is bracketed
  by Trash's handler and storage hooks, where the rest of the behaviour
  lives — the default handler skips Pathauto and removes the path
  aliases and menu links core would have removed. `TrashStateApplier`
  invokes them around the write. The timestamp is still written
  directly rather than by calling `delete()`, because Trash's own path
  stamps the request time and the source's deletion time is the value
  worth keeping.
- **Restore cannot be expressed by the serializer.** Fields that
  serialize to nothing are omitted, so a restored entity packages with
  no `deleted` key — an absence, not a NULL. Since "absent means leave
  alone" is load-bearing across the applier, absence is read as a
  restore only where it is known that the field is Trash's and the
  target is currently trashed. The restore itself is handed to Trash
  wholesale.
- **Trash's scope is the entity type, not the bundle.**
  `trash.settings` can narrow to bundles, but that list decides only
  whether a *local* delete soft-deletes. `Trash::restoreEntity()`
  checks the entity type alone, commented "so restore still works after
  a bundle is dropped from trash.settings". Narrowing our reads by
  bundle looked like a tightening and was a regression.

Trash supports any entity type whose storage is or extends
`SqlContentEntityStorage` — on the reference project that is all 18
content entity types, core and contrib alike.

A mixed-config entity type is the case that exercises all of this at
once: with Trash enabled for `node` but narrowed to `article`, deleting
an article soft-deletes while deleting a page really deletes, on the
same entity type in the same request. The projection records those as
the two states they are — `trashed` for the survivor, `deleted` for the
tombstone. They differ in timing too, which is easy to trip over in a
test: a soft delete is a save and indexes inline, while a real delete
is queued, because by the time `hook_entity_delete` runs there is
nothing left to read.

## Validation

`TrashIntegrationTest`, 16 kernel tests. The four that carry the
feature:

- `testTrashStateSurvivesPackageRoundTrip` — trash on source, package,
  apply onto a live target, target ends up trashed and still present.
- `testRestoreSurvivesPackageRoundTrip` — the reverse, which is the
  direction the serializer cannot express.
- `testPromotedTrashFiresTrashHooks` /
  `testPromotedRestoreFiresTrashHooks` — that promoting hands the state
  to Trash rather than writing a field behind its back.

`testMixedBundleConfigurationTakesBothDeletionPaths` covers the
entity-type/bundle split end to end: both deletion paths on one entity
type, and the two projection states they produce.

Flip-tested: disabling the reconciliation fails exactly the three
behavioural tests and nothing else. Treat any test here that does not
fail when the behaviour is removed as decoration — the first three
tests in the file passed while the feature was broken.

`testTrashStillStoresStateInTheDeletedField` asserts the field exists,
is still provided by `trash`, and is still internal. It exists to fail
loudly if a Trash release moves the storage.

## Open Questions

- The feature is proven by kernel tests. It has not been exercised by a
  real push between two real environments. This is the only substantial
  unknown left.

## References

- `docs/working-on-this.md` — operational notes for picking this module
  up cold: the two-repo mirroring loop, test timing, and the traps
  already paid for.
- ADR 0003 — remote dispatch design (the send side generally).
- ADR 0006 — how a deletion gets selected for dispatch.
- Trash module: https://www.drupal.org/project/trash
