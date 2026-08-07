# Working on content_graph

Operational notes for anyone — human or agent — picking this module up
without prior context. Not design rationale; that lives in
`docs/decisions/`.

## Two repos, and only one of them gets commits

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

## Environment state as of 2026-08-06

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

