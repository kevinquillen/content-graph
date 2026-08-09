# Decision 0008: Field-level conflict resolution

**Status:** proposed
**Date:** 2026-08-09
**Owner:** content_graph maintainers
**Affects:** `content_graph` import path; `content_graph_remote` admin UI

## Context

Conflict detection currently has one outcome: refuse the package. When the
target's hash differs from what content_graph last imported there —
somebody edited it on the target — `PlanItemStatus::Conflict` blocks, and
because one blocking item blocks the whole plan, a single edited node stops
nine clean ones.

The rigidity is right. Overwriting is destructive and the applier writes
*whole entities*, so an apply replaces every field with the packaged value,
including ones the source never touched. But two things about the current
behaviour are worse than they need to be:

- **The block is all-or-nothing per package.** There is no way to accept
  the clean items and deal with the conflicted ones separately.
- **The report says only "conflict".** It names the entity and not what
  diverged, so the operator cannot tell whether the difference is a typo
  fix worth keeping or a stale draft worth discarding without opening two
  revisions side by side.

What exists to build on:

- `ImportPlanItem` already carries `packagedHash`, `targetHash` and a
  `detail` array, so a conflicted item knows *that* it diverged.
- `ContentEntitySerializer` produces the same `fields` shape for a live
  entity that the package carries, so both sides of a comparison are
  available in the same form.
- The package carries `revision_uid_uuid`, `revision_log` and `changed`, so
  incoming authorship is available; the target's current revision supplies
  the same for its side.
- `ImportPlannerInterface::plan()` is read-only and separate from apply, so
  a plan can be computed without claiming a job or touching its package.

What does not exist:

- Nothing computes a field-level difference.
- `ImportApplierInterface::apply()` takes a package path and applies
  everything in the plan. There is no way to express "apply these items,
  skip those, and for this one take the packaged title but keep the local
  body".

## Decision Drivers

- A conflict an operator cannot see the shape of is a conflict they cannot
  resolve.
- Whatever ships must not make overwriting easier by accident than
  reviewing.
- The unattended path (cron) has no operator, and must stay safe when
  nobody is watching.
- Drupal records authorship per *revision*, not per field. Any design that
  needs per-field attribution is not buildable without walking revision
  history, and would be ambiguous when there are many revisions.

## Considered Options

### A. Relax the block: apply conflicts as ordinary revisions (rejected)

Treat a conflict as a normal update and let the target's edit be
superseded.

**Why not?** The applier writes whole entities, so this silently reverts
every field the target changed, not only the ones the package meant to
update. It also publishes: the applied revision becomes default. The
target's editor sees the page change under them with no signal, and the
revision log credits the importer. Both revisions survive, so nothing is
destroyed — but nobody is told to go looking.

### B. Field-level accept/reject, resolved on the target (chosen — see
below for scope)

Show what the package would change, field by field, and let the operator
choose per field.

### C. Apply conflicts as a non-default (pending) revision (chosen as a
complement, not an alternative)

Write the incoming content as a pending revision rather than the default
one. Nothing goes live, nothing is overwritten, and the target's editor
resolves it in Drupal's own moderation UI.

**Why both?** They serve different operators. B suits someone who knows
what the package was for and can make the call now. C suits a target where
the person who should decide is an editor who was not involved in the push.
C is also strictly non-destructive, which makes it the right default for
the unattended path.

### D. Three-way merge with conflict markers (rejected)

Compose a merged result from base, source and target the way git does.

**Why not?** A merged entity is a state that never existed on either site,
so its hash matches no package and the *next* import conflicts too.
Resolution has to converge the two sites, not invent a third version.

**Correction, 2026-08-09.** This originally also claimed there is no common
ancestor to merge against. That is true for the case this ADR is about —
two sources pushing to one target, where the target has no record of what
either source last agreed with. It is **false for a pull**, and the
difference matters enough to record here rather than leave the wrong
reasoning in place.

`content_graph_revision` stores a `revision_hash` per revision, indexed,
and `content_graph_import_log.imported_hash` records what a pair of sites
last agreed on. Together they identify the local revision that was the last
shared state — a real ancestor, found by lookup rather than reconstructed.
A pull can therefore merge three ways where a push cannot. ADR 0009 carries
that design and its limits.

## Decision

**Ship the diff first, and decide the rest on what it shows.**

Three stages, each independently useful, in this order:

### Stage 1 — a field-level diff, read-only

A service that compares a packaged payload against the live target entity
and reports per field: added, removed, or changed, with both values. The
target side comes from `ContentEntitySerializer`, so both sides are the
same shape and the comparison is like against like.

Surfaced in three places that already exist: the conflict's plan item
`detail`, `content-graph:import-plan` output, and the import log's job
detail page (ADR 0006), where a conflict currently shows only its status.

Fields redacted by `SensitiveFieldRedactor` are reported as redacted rather
than compared, since both sides hold the same placeholder and equality
there proves nothing.

**Nothing decides anything at this stage.** It is a report. It is also the
prerequisite for everything below, and it will show whether conflicts are
frequent enough to justify them.

### Stage 2 — decisions, expressed as data

`ImportApplierInterface::apply()` grows an optional decisions argument: per
plan item, and per field within an item, whether to take the packaged value
or keep the target's. Absent decisions mean today's behaviour exactly.

Two consumers, both on the target, differing only in how the decision is
collected:

- **Drush interactive.** `content-graph:import-apply --interactive` plans,
  prompts per conflicted field, applies. One process, one session, nothing
  to persist.
- **Drush unattended.** Flags for cron: a blanket policy per run —
  overwrite, keep-target, or block. No prompting, and safe by default,
  because nobody is watching.

### Stage 3 — the admin wizard

The same decisions collected in a form, on the target, for operators who do
not have a shell.

Two paths, and the difference matters:

- **The synchronous upload form** already computes a plan for its preview,
  so the wizard is a step in a form it already renders. Cheap.
- **Draining the async queue from the admin screen** is harder, and the
  cost is the queue rather than the wizard. A worker runs headless, claims
  the job, applies, and deletes the parked zip in a `finally`. There is no
  request to pause.

  The way round it is to **plan before claiming**: the admin screen plans
  each queued job first — the planner is read-only — and surfaces the
  wizard for conflicted jobs before the worker ever starts. Decisions ride
  the form into a single apply. Nothing pauses mid-flight, no job state is
  added, and the zip is untouched because the job was never claimed.

  Cron-driven drains keep today's behaviour: block, record, surface in the
  import log for someone to resolve from the same screen later.

## Consequences

### Positive

- A conflict becomes legible. "Which fields, holding what, last changed by
  whom and when" is enough to decide without opening revisions manually.
- The all-or-nothing block softens without weakening the guarantee: clean
  items can proceed while conflicted ones wait for a decision.
- Each stage is useful alone. Stopping after stage 1 leaves the system
  better than it is now.

### Negative

- **A field-level resolution creates a state that existed nowhere.** Its
  hash matches no package, so the next import from the same source
  conflicts again. Resolution converges the two sites only if the result is
  pushed back to the source, and nothing enforces that.
- **Decisions are an operator-supplied override of a safety check.** The
  more convenient they are, the more likely someone clicks through them.
  The UI has to make reviewing easier than overwriting, not the reverse.
- More surface on the apply path, which is the part of this module where a
  bug destroys content.

### Neutral

- **Authorship is per revision, not per field.** The UI can say "the
  target's current revision was made by X on Y, and it differs in title and
  body". It cannot attribute individual fields to individual people without
  walking revision history, which is out of scope.
- **Incoming authorship is a source-site uuid.** It resolves to a name on
  the target only if that user was also promoted. Otherwise a bare uuid is
  shown, which is least helpful exactly when it is most wanted. Worth
  deciding whether the package should carry a display name alongside.
- Non-default-revision apply (option C) is recorded here but is a separate
  piece of work; it interacts with `content_moderation` and needs its own
  thinking.

### Future Work

- Push a resolution back to the source, so the two sites converge rather
  than the target holding a third version.
- A warning when an apply overwrites fields the package did not originate —
  the silent case ADR 0007 records, which is adjacent but not the same
  problem.

## Validation

Stage 1 is testable in isolation: two payloads in, a set of differences
out, including the redaction case and fields present on only one side.

Stages 2 and 3 need a test that a decision is *honoured* — a conflicted
apply with "keep target" for one field and "take packaged" for another,
asserting the saved entity holds one of each. That test is the point of the
feature and should be written before the UI.

## Open Questions

- Does the diff show that conflicts are common enough to justify stages 2
  and 3 at all? This is the question stage 1 exists to answer, and the
  reason it ships first.
- Should a field-level resolution be pushed back to the source
  automatically, offered, or left manual?
- What is the right unattended default: block (today), or keep-target?

## References

- ADR 0006 — the import log this would surface diffs in.
- ADR 0007 — records the adjacent silent case: two sources diverging, where
  conflict detection does not fire at all.
- `PlanItemStatus::Conflict`, `ImportPlanner::planEntity()`.
