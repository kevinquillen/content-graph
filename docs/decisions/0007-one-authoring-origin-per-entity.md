# Decision 0007: One authoring origin per entity, enforced by convention

**Status:** accepted
**Date:** 2026-08-07
**Owner:** content_graph maintainers
**Affects:** operational practice; `content_graph_staging` destination config

## Context

An entity's identity in this module is its uuid. Everything downstream
depends on that: the matcher resolves a target by uuid, the planner
compares hashes per uuid, the import log keys on uuid, and a promoted
deletion is addressed to a uuid.

Drupal generates uuid v4 from `random_bytes(16)` — 122 random bits, from a
CSPRNG rather than from time or hostname. So two environments creating
content simultaneously will **never** collide: roughly 2.7e18 entities
across all environments before a 50% chance of any collision anywhere.

The hazard is the exact opposite, and it is certain rather than unlikely.
If the same article is authored on two environments, they hold two
unrelated entities with two different uuids, permanently. Observed
consequences:

- Pushing one creates a *second* copy on the target alongside its own.
- Trashing one and pushing reports `skip_absent_deletion`, because the
  target has no entity with that uuid. The node is visibly present on the
  target, which makes the correct outcome read as a bug.
- Nothing detects it. Both sites are internally consistent.

The realistic *collision* is the serial ID, not the uuid: two sites
independently allocating `nid` 6986 to different content is routine. That
is already handled — `PlanItemStatus::IdCollision` blocks rather than
inserting over the top.

## Decision Drivers

- Identity cannot be inferred from content; it can only be preserved or
  declared.
- Getting equivalence wrong overwrites real content, which is the failure
  this module's whole design avoids.
- The project already relies on a directional convention for one entity
  type and it has held.

## Considered Options

### A. A uuid remap table, per destination (rejected)

Store local-uuid → target-uuid pairs so a package can be rewritten on the
way in.

**Why not?** A human still has to declare that two entities are the same,
so it does not remove the judgment — it only stores it. And by the time
two entities exist they have two revision histories, two sets of incoming
references and two sets of aliases. Reconciling those is a content merge,
not a data transform, and the table would imply otherwise.

### B. Match on content: title, path alias, or a sync key (rejected)

Treat entities as equivalent when some field agrees.

**Why not?** Guessing. Two nodes called "About Us" may or may not be the
same thing, and a wrong match silently overwrites content. Worse than the
drift it fixes.

### C. A shared central registry database (rejected for now)

Every environment reports to a common store what it created, where, and
under which uuid.

**Why not?** It makes divergence *visible* but still cannot reconcile it —
equivalence remains a human judgement. And it buys that visibility with a
writable database reachable from production, which is an availability and
security surface, plus a per-save remote write and a new question about who
arbitrates when the registry and a site disagree. Not worth it until
cross-environment queries are something anyone actually reaches for.

### D. One authoring origin per entity type (chosen)

## Decision

**Each entity type has exactly one environment where its content is
authored. Everywhere else receives.**

This is a governance rule, not a mechanism, and deliberately so: identity
cannot be inferred, so the only way to keep two environments agreeing on
it is to ensure content is created in one place and promoted from there.

Note the constraint is on *authoring location*, not push direction. A rule
phrased as "only push from staging to production" does not prevent drift,
because content created locally and pushed to dev diverges just as surely.
Push direction is downstream of authoring origin.

Precedent: taxonomy terms on this project are authored on production and
pulled downward, so their IDs never diverge. That convention has held; this
generalises it.

## Consequences

### Positive

- Divergence stops being possible for content that follows the rule,
  rather than being detected after the fact.
- No new infrastructure, no new coupling, nothing to keep in sync.

### Negative

- **Unenforced.** Nothing in the code prevents authoring in two places;
  the first symptom is a confusing `skip_absent_deletion` or a `conflict`
  much later. This is the real cost of choosing convention over mechanism,
  and it is accepted because the mechanisms available are worse.
- Editors and developers have to know the rule. A rule that lives only in
  a document is a rule that gets violated.
- Content already diverged before this was written stays diverged. There is
  no migration, by the reasoning in options A and B.

### Neutral

- The levers that exist are advisory and worth using: `protected` on a
  destination plus the `dispatch to protected destinations` permission, and
  the drag order on the destinations page so the least destructive
  destination is the one picked by accident.
- `conflict` remains the backstop when a target has been edited
  independently. It blocks the package rather than overwriting, which is
  the correct outcome and now reports its reason (ADR 0006 correction).

  It does **not** cover two sources pushing divergent edits of the same
  entity to a shared target. Conflict compares the target's hash against
  what was last imported there, so a target changed only by imports never
  diverges and the check never fires. The applier writes whole entities,
  not changed fields, so the second push restores every field from its own
  package — reverting anything the first push introduced that its own
  source never had.

  Reviewed 2026-08-09 and accepted as-is. Both revisions survive, so
  nothing is lost and the target's history is the record; resolving means
  reading the two revisions and composing a third by hand. The gap against
  a git merge is not that resolution is manual but that **nothing signals
  it is needed** — the second push succeeds cleanly, and the revision log
  says "Imported by content_graph" for both.

  If that becomes a problem, the cheap fix is a warning rather than a
  block: the applier already holds the packaged hash and the target's, so
  a `create_revision` whose target hash was not the one last imported
  could name the fields it is about to overwrite. A payload diff, not new
  infrastructure. Deliberately not built — one authoring origin per entity
  makes the case rare, and a warning nobody acts on is noise.

### Future Work

- **Origin stamping — prototyped and shelved on 2026-08-07.** Recording per
  entity which environment authored it, carried in the package and
  preserved rather than overwritten on import, so any site can answer
  "where was this authored" without shared infrastructure.

  It was built and reverted the same day, for reasons worth keeping:

  - **It records data nothing reads.** The value is in *enforcement* — a
    preflight refusing a package whose entities claim an origin the sender
    is not. Without that, the column is provenance for its own sake.
  - **The surface is out of proportion to that.** It touched the install
    schema, the indexer's constructor, the traversal's closure output,
    three call sites in the package builder, and added a database write per
    applied entity.
  - **It cannot help with content that predates it**, which on this project
    is nearly all of it. Backfilling would stamp content with wherever it
    currently sits rather than where it was authored — recording the drift
    as if it were provenance.
  - **The one divergence observed so far was not authoring drift**: it was
    the `imported_hash` defect fixed in the same week. So the problem this
    guards against has not actually occurred.

  Two design constraints are worth preserving for whoever picks it up. The
  environment name cannot come from the database, because these
  environments are clones and share a `system.site` uuid — verified. And it
  cannot be inferred from the host, because auto-detecting Acquia's
  `AH_SITE_ENVIRONMENT` or any equivalent is right only on the platforms
  one happens to know and silently wrong elsewhere. It has to be declared,
  in settings.php, which also keeps it out of `drush cex` — an exported
  environment name would be imported everywhere and make every environment
  claim to be whichever one ran the export.

  Revisit if authoring drift actually happens, and build the preflight
  check in the same change rather than the column alone.
- **A direction or tier on destinations.** ADR 0005 records that deletions
  travelling upward are the dangerous direction, because that is where the
  target knows more than the source. That is currently a documented
  convention with no check behind it.

## Validation

Nothing to test: this is a practice, not code. The absence of a test is the
honest signal that it is unenforced.

## Open Questions

- Whether the rule holds in practice, or whether drift is frequent enough
  to justify the origin stamp and a preflight check. Worth revisiting after
  a few months of real promotion rather than guessing now.

## References

- ADR 0005 — deletion promotes as Trash state; records the upward-direction
  hazard.
- ADR 0006 — deletions are selected, not queued.
- `docs/working-on-this.md` — the taxonomy-terms convention this
  generalises.
