# Propagating deletions between environments

Working document for `feat/delete-push`. Records what already exists, what
is being built, and the decisions behind it.

The module promotes content that is present. It has never told a target
that something is gone. This is that feature.

## Picking this up cold

Written for a session with no prior context. Read this section first.

### Two repos, and only one of them gets commits

`content_graph` is developed here and **vendored** into the Drupal site as
tracked files, not a submodule and not a composer path repo:

- `~/Projects/content_graph_module` is the module's own repo and the home
  of its real history. **Commit here, in logical per-defect commits.**
- `~/Projects/PTELS/docroot/modules/custom/content_graph` is the vendored
  copy. It is where DDEV, PHPUnit and the linter run, so edit and test
  there. **Do not commit there.** Kevin commits that side himself, in
  periodic lumps, reusing one generic message.

**Paths differ per machine, so check before trusting them.** An earlier
session wrote `~/Projects/digitalpromise` and `~/Projects/content_graph`,
which are that machine's names for the same two repos. `~/Projects/PTELS`
is the site checkout whose DDEV project is still *named* `digitalpromise`,
and `~/Projects/content_graph` here is a stale unrelated tree with no git
history — not the module repo. Confirm with `git -C <path> log` first.

So the loop is: edit and test in the site checkout, mirror changed files to
the module repo, commit there. Always finish by confirming the trees agree:

```
diff -rq ~/Projects/PTELS/docroot/modules/custom/content_graph \
         ~/Projects/content_graph_module | grep -v '\.git\|settings.local.json'
```

Mirroring is gated on Kevin signing off, not on an edit being finished.

### Running things

Everything runs through DDEV from `~/Projects/PTELS`:

```
ddev linter --fix # PHPCS + PHPStan, never truncate its output
ddev exec 'vendor/bin/phpunit --filter SomeTest (module path)'
```

**Never run the full content_graph suite as a routine check.** It is ~14
minutes against ~22 seconds for one class, and Kevin runs it himself.
Filter to what changed and say so if a change plausibly reaches wider.

The cost is structural: 164 unit tests run in 1.16s, 279 kernel tests take
~832s. `KernelTestBase::setUp()` is the expense. Anything provable without
a container belongs in a unit test.

Two dead ends already investigated, do not re-propose. `paratest` needs
PHPUnit ^13 while Drupal ships 11.x. And `#[RunTestsInSeparateProcesses]`
is not the cost: stripping it from all 57 kernel files made the suite
*slower*, 11:44 to 13:46, with all tests still passing.

### Traps already paid for

- **A service factory must never return NULL.** Drush's ReverseContainer
  walks constructor arguments, so a NULL service breaks *every* Drush
  command including `pm:install`. Use a null-object class. See
  `NullNeo4jClient`.
- **Never `private readonly` on a class extending a Drupal base** that
  already declares the property, or that gets serialized. `FormBase` and
  `ControllerBase` both bite. Use `protected`, never `readonly`.
- **Taxonomy terms are authored on production** and pulled downward so IDs
  never diverge. Do not suggest creating them locally and promoting up.
- **The import queue is deliberately not on cron.** Draining
  `content_graph_import` is a scheduled ops job by choice.

### Environment state as of 2026-08-05

Two machines are in play and their sites differ. On the machine holding
`~/Projects/PTELS`:

- Module repo branch: `feat/delete-push`. The site checkout is on
  `test/content-graph`.
- `trash` is **composer-installed but not enabled** on this site, so
  `trash.manager` does not exist in the container and nothing exercises
  the feature outside the test suite. The kernel tests enable it
  themselves, so they run regardless.
- `content_graph_neo4j` is enabled but **not configured**, which is
  harmless now but was the source of the NULL-service saga.
- `content_graph_api` is **not enabled**, so none of the read-API work is
  exercised by a normal push.
- The site working tree is intentionally dirty; that is Kevin's to commit.

The earlier machine had trash enabled with `enabled_entity_types` set to
`node` only.

### Verifying the feature still works

```
ddev exec 'vendor/bin/phpunit --filter TrashIntegrationTest (module path)'
```

Twelve tests, and four of them carry the feature:

- `testTrashStateSurvivesPackageRoundTrip` — trashes on the source,
  packages, applies onto a live target, asserts the target ends up trashed
  and still present.
- `testRestoreSurvivesPackageRoundTrip` — the same in reverse, which is
  the direction the serializer cannot express, since a restored entity
  packages with no `deleted` key at all.
- `testPromotedTrashFiresTrashHooks` and
  `testPromotedRestoreFiresTrashHooks` — that promoting hands the state to
  Trash rather than writing a field behind its back.

The first three tests in the file passed while the feature was broken,
because the packager could not load trashed entities and nothing noticed
until a round trip existed. Treat any test here that does not fail when
the behaviour is removed as decoration.

**Container rebuilds matter in these tests.** Trash registers its
per-entity-type handlers from a compiler pass that reads `trash.settings`
while the container is being built, so enabling an entity type in `setUp()`
leaves it with no handler until `rebuildContainer()` is called. A test that
silently gets a NULL handler will pass for the wrong reason.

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

## What was left, and what happened to it

All of the 2026-08-05 list is closed. Kept with its outcome, because
several of them turned out to be different problems than they looked.

- [x] **Round-trip test through an actual package.** Already existed by the
      time the list was written; the checkbox was stale.
      `testTrashStateSurvivesPackageRoundTrip`.
- [x] **Decide whether restore propagates.** It did not, and could not
      have. The serializer skips fields that serialize to nothing
      (`ContentEntitySerializer.php:176`), so a restored entity packages
      with no `deleted` key at all — not a NULL, an absence. The applier
      writes only the fields the payload carries, which is deliberate and
      load-bearing: "absent means leave alone" is what stops an import
      blanking everything the package does not mention. So the fix could
      not be in the serializer. `TrashStateApplier` reads absence as a
      restore in the one place that knows the field is Trash's and the
      target is currently trashed, and hands the restore to Trash.
- [x] **Trash config must match on both ends.** The preflight message now
      names the remedy — `trash.settings enabled_entity_types` on the
      target, or installing Trash if the site lacks it — chosen by whether
      trash is installed. Matched on field name *and* type, so a site's own
      field called `deleted` collects no irrelevant advice.
- [x] **Purge does not propagate, and should not.** Documented in the
      README under Deletions rather than built.
- [x] **Decide the fate of `content_graph.deletions` config.** Deleted.
      Trash is the central bus for what a deletion means; the target's real
      gate is `trash.settings`, and a second gate would be config implying
      a capability nothing implements. `update_10004` removes the active
      config object.
- [x] **Note on `setInternal(TRUE)`.**
      `testTrashStillStoresStateInTheDeletedField` asserts the field
      exists, is still provided by `trash`, and is still marked internal.
      It fails loudly if a Trash release moves the storage.

## What the list did not know about

Three problems found while closing it. Two were real defects in the shipped
feature.

**Promoting a trash bypassed Trash entirely.** Writing `deleted` as a plain
field value trashes the row and nothing else. A local soft delete is
bracketed by Trash's handler and its storage hooks, which is where the
behaviour actually lives — the default handler skips Pathauto and removes
the path aliases and menu links core would have removed on a hard delete.
A promoted deletion left the target with an alias still pointing at trashed
content. The timestamp is still written directly, because Trash's own path
stamps the request time and the source's deletion time is the value worth
keeping, but the handler and hooks now run around that write.

**The projection reported trashed content as live.** This is the one worth
remembering, because the instinct is backwards. *Without* Trash the index is
correct: `delete()` fires `hook_entity_delete`, the indexer tombstones the
row. *With* Trash the same `delete()` is a save, so it arrives as
`hook_entity_update` and `indexEntity()` refreshed the row with `deleted`
hardcoded to 0. Installing Trash more widely would have guaranteed the
broken case rather than the working one.

The fix could not be to set `deleted` from the trash state.
`content_graph_entity.deleted` means "tombstone: gone", and it is what
`GraphTraversal` filters on in four places and `ContentPackageBuilder` skips
on in three. Writing it for a trashed entity makes trashed content
unpackageable — which is the entire feature. They are two columns because
they are two states, and `trashed` is the new one. `update_10005` adds it;
`drush content-graph:rebuild` backfills.

**Everything that touches Trash now goes through `TrashBridge`.** Three
callers needed the conversation and duck-typing `trash.manager` at each
would have spread knowledge of an optional contrib module across the
codebase.

## The design settled, and moved to ADRs

The reasoning now lives in `docs/decisions/`, which is where it belongs
once it stops changing weekly:

- **ADR 0005** — deletion promotes as Trash state rather than as
  tombstones. Carries the rejected alternatives and the measured
  reference blast radius.
- **ADR 0006** — deletions are selected on the trash listing rather than
  accumulated in an outbox. Carries the outbox as a rejected option, with
  the feedback loop it created.

Everything above this line is the working history that got there. Treat
the ADRs as current and this document as the trail.

### A correction worth keeping

An intermediate version of this section recorded the per-bundle asymmetry
as *closed*, by having `TrashBridge::managesDeletion()` check Trash's
entity-type/bundle setting as well as the field, and by blocking an
import at preflight when the target had not listed the bundle.

**Both were reverted, and the doc was wrong for a while.** The bundle list
decides only whether a *local* delete soft-deletes; it does not decide
whether an entity is in the bin. Narrowing the read by bundle made a
still-trashed entity report as live once its bundle was dropped from
`trash.settings`, which made the projection lie and left an incoming
restore unhonoured. Trash draws the line the same way:
`Trash::restoreEntity()` checks the entity type alone. The preflight
finding blocked packages that would have applied correctly, because the
field exists for every bundle of an enabled type.

Recorded because the mistake is an attractive one — it looks like a
tightening — and because a document asserting a capability the code does
not have is the same failure as config that implies one.

## Still open

- [ ] **The per-bundle asymmetry is reasoned about, not fully tested.**
      Trash adds the field per entity type while `TrashStorageTrait::delete()`
      honours the bundle list, so a type enabled for some bundles carries
      the field everywhere and soft-deletes only where listed.
      `testTrashStateIsReadPerEntityTypeNotPerBundle` covers the case that
      broke; the wider matrix does not have coverage.
- [ ] **Trash is not enabled on the PTELS site.** The feature is proven by
      kernel tests, which enable it themselves. It has not been exercised
      by a real push between two real environments. This is the largest
      remaining unknown.
- [ ] **Whether explicit selection is practical.** Nothing dispatches a
      deletion automatically, so an operator who forgets leaves the target
      stale. Deliberate, and the decision most worth revisiting after real
      use. See ADR 0006.
- [ ] **No deletion-specific permission.** The send actions reuse
      `send content graph to staging`. Separating "may promote content"
      from "may promote deletions" was deferred because it is a live-site
      migration step: nobody can send a deletion until it is granted.
- [ ] **No target-side reference check.** "What still points at this" is
      one query against the edge table, and is the guardrail stock Drupal
      cannot offer. Soft deletion reduced its urgency, since nothing is
      destroyed, but it is the check with the most value left unbuilt.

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
- 2026-08-05, second session, different machine: closed the whole open
  list. Deleted the deletion policy config, extracted `TrashBridge`, made
  the applier run Trash's own delete and restore path, taught the
  projection to record soft deletes in a new `trashed` column, and pointed
  the preflight message at the actual remedy.
- 2026-08-05: established what Trash can cover. The gate is the storage
  class — anything whose storage is or extends `SqlContentEntityStorage` —
  not the entity class, so an entity extending `ContentEntityBase` on
  custom or external storage would not qualify. On this site that excludes
  nothing: all 18 content entity types are supportable, core and contrib
  alike. Supported is not enabled; `trash.settings` remains opt-in per
  type and optionally per bundle.
