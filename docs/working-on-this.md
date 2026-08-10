# Working on content_graph

Operational notes for anyone — human or agent — picking this module up
without prior context. Not design rationale; that lives in
`docs/decisions/`.

## Two repos, and only one of them gets commits

`content_graph` is developed here and **vendored** into the Drupal site as
tracked files, not a submodule and not a composer path repo:

- `~/Projects/content_graph_module` is the module's own repo and the home
  of its real history. **Commit here, in logical per-defect commits.**
- The site checkout's `docroot/modules/custom/content_graph` is the
  vendored copy — `~/Projects/PTELS/...` on one machine, a different project
  elsewhere. It is where DDEV, PHPUnit and the linter run, so edit and test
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

## Running things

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

## Code style beyond PHPCS

Separate logical steps inside a method body with blank lines: before a
guard clause, before the final return, between groups of related
assignments. Kevin's preference, and PHPCS does not enforce it, so it will
not be caught by `ddev linter` — it has to be a habit.

The objection is to bodies where every statement abuts the next: the blank
lines mark where one step ends and the next begins, so the shape of a
method is legible before reading it line by line. Related assignments stay
adjacent as a unit — an initialise-then-fill pair is one step, not two.

Applies to new code and to code being edited. Do not reformat untouched
files just to apply it.

## Traps already paid for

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

## Where this was left, 2026-08-10

Deletion promotion is **working and deployed**, verified end to end from a
local checkout to a dev environment. That was the open question in ADR 0005
and it is now closed. 540 tests, PHPStan and PHPCS clean.

What shipped, in the order it matters:

- Deletion promotes as Trash state (ADR 0005), selected on the trash
  listing (ADR 0006), with per-destination bulk actions and a confirm form
  that names what it is about to send.
- An import log at `/admin/content/content-graph/import-log`, with status
  tabs and per-entity outcomes. `content-graph:import-run` (`cgir`) drains
  the queue and reports per job.
- Field-level conflict diffs (ADR 0008 stage 1) — read-only, surfaced on
  the plan item, in `cgip`, in the import log, and back on the source
  through the preview response.

What is **decided but not built**: ADR 0007 (one authoring origin per
entity type — a governance rule, unenforced), ADR 0008 stages 2 and 3
(accept/reject decisions), ADR 0009 (check a destination from the edit
form, and pull from it). Read 0009's open questions before starting it; it
grew considerably and its own conclusion is that the merge design handles
structured content worst, which on a Site Studio or Paragraphs site is most
of the content anyone would want it for.

### Not exercised by a human

- The Views Bulk Operations path from `/admin/content` to the send form.
  Correct and tested after two real bugs were found in it, but never
  clicked in a browser.
- Creating and pushing a **new media item or taxonomy term**. Those use
  `revision_id` rather than `vid`; the branch is tested but has not met real
  content.
- **Deleting a composite entity** — a trashed node with paragraph or
  `cohesion_layout` children. Everything verified so far was flat nodes.
  This is the first thing worth trying on a Site Studio site.

### Picking this up on a Site Studio or Paragraphs project

Both submodules exist and are fully built, and neither is enabled on the
PTELS site because their contrib dependencies are absent there:

- `content_graph_paragraphs` — a provider plus an
  `entity_reference_revisions` rehydrator, which is needed because that
  field type carries both `target_id` and `target_revision_id` and both have
  to be remapped.
- `content_graph_site_studio` — a provider, a JSON reference walker, a
  rehydrator, and **two content preflights**. Enable it or you fall back to
  `DefaultEntityProvider`, which traverses `entity_reference_revisions` but
  runs neither the walker nor the preflights.

Read `docs/site-studio-validation-runbook.md` first. Then know these four
things, because they are the ones that bite:

1. **Site Studio hides references in four shapes** inside `json_values`:
   `[media-reference:type:uuid]`, `"componentContentId":"cc_<uuid>"`,
   `type::numericId`, and paired `{entity, entity_type}` keys. The walker
   covers all four, quoting Cohesion's own `LayoutCanvas` constants as the
   source of truth.
2. **The `type::numericId` link form uses local IDs, not uuids.** A link
   stored as `node::6986` points at whatever node 6986 happens to be on the
   target. It resolves to the wrong content rather than breaking, which is
   worse. The walker surfaces these so the provider can warn; it cannot
   repair them.
3. **The paired-key form has never met real content.** Its docblock records
   "zero occurrences on ECT landing pages today" — it ships covered on
   principle. On a site using block or node reference elements it is the
   least proven path.
4. **A node's hash does not cover its children.**
   `GraphIndexer::referenceFingerprint()` hashes the uuids an entity points
   at, not their content, so changing a paragraph's text leaves the node's
   hash unchanged. Anything reasoning about "has this changed" has to think
   in closures, not entities. This is why ADR 0009 rejected a cheap
   hash-comparison endpoint.

Site Studio components are **config**, so `cohesion_sync` has to have
deployed them to the target. content_graph moves content; the two
preflights check for the gap rather than closing it, and one of them —
`CohesionFieldUuidDriftPreflight` — exists because a component re-created
by hand on the target gets fresh field UUIDs, and then the layout renders
structurally with every field blank.

### Operational things that will recur anywhere

- **Trash config must match on both ends.** `trash.settings`
  `enabled_entity_types` decides which types get the `deleted` field. A
  mismatch blocks at preflight with a message naming the remedy.
- **Operators need `view deleted entities` as well as `access trash`.**
  With only the first they see the trash listing but are not offered the
  send action, which reads as the feature being broken.
- **The import queue is deliberately not on cron.** `drush cgir` on the
  target, or nothing applies. "Dispatched" means accepted and queued, not
  applied — this cost an hour of confusion.
- **`job_retention_seconds: 0`** keeps import history permanently. Package
  zips are still swept.

## Verifying deletion promotion still works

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

