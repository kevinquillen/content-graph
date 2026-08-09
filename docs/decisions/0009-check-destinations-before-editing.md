# Decision 0009: Check destinations from the entity edit form

**Status:** proposed
**Date:** 2026-08-09
**Owner:** content_graph maintainers
**Affects:** `content_graph_staging`; `content_graph_remote` if pull is
pursued

## Context

ADR 0007 records the rule that keeps environments agreeing on identity:
one authoring origin per entity type, everywhere else receives. It also
records that the rule is **unenforced** — nothing prevents authoring in two
places, and the first symptom arrives much later as a `conflict` or a
`skip_absent_deletion` that reads like a bug.

The moment that matters is the moment before someone types. An editor
about to change a node has no way to ask whether the copy on dev, stage or
production has moved on since theirs. They find out when a push is refused,
by which point the divergence exists and someone has to reconcile two
revisions by hand.

ADR 0008 stage 1 added the missing half of the answer: a package's
differences against the entity a destination holds, field by field. It is
surfaced on the send form's preview, so it answers "what would this push
overwrite" — but only once the operator has already decided to push, and
only for a `conflict`.

What exists that this would build on:

- `AsyncRemoteImportClient::previewAsync()` posts a package to a
  destination and returns its plan. **Auth already flows the right way**:
  the source holds the destination's credentials, because that is how
  pushing works.
- The destination's preview response now carries each item's `detail`,
  including the field-level diff.
- `StagingDestination` config already names every destination, with
  `protected` and drag ordering.

What does not exist:

- Any endpoint that **serves** a package. Every `content_graph_remote`
  route receives one. Pulling a destination's version of an entity has
  nowhere to fetch from.
- A diff for any status other than `conflict`. An entity that simply
  differs, or that the destination has never imported, plans as
  `create_revision` with no differences attached.

## Decision Drivers

- Preventing a divergence is worth more than detecting one, and the only
  moment prevention is possible is before the edit.
- ADR 0007's rule currently lives in a document. An affordance at the point
  of authoring is what would make it operative.
- Anything on an entity form is on a hot path. It must not slow down
  editing for people who never use it.

## Considered Options

### A. A dedicated read endpoint on the destination (rejected for now)

Add `GET /content-graph/entity/{type}/{uuid}/state` returning hash,
changed, label.

**Why not?** It is the efficient answer — one indexed row, no package build
— but it needs its own endpoint, its own auth, and its own permission on
every destination. And the hash it would return **does not cover the
closure**: `GraphIndexer::referenceFingerprint()` hashes the uuids an
entity points at, not their content, so a node whose paragraph text changed
has an unchanged hash. A check built on it would report "identical" for
content that plainly is not. Answering properly means a closure hash, which
is a new thing to compute and keep current.

### B. Reuse the preview endpoint (chosen for the check)

Build a one-entity package locally, post it to the destination's existing
preview, read the plan back.

**Why?** It needs no new endpoint, no new auth and no new permission, and
it reuses the closure walk — so it answers for the paragraphs too, which
option A cannot without new machinery. The cost is a package build per
check, which is why it is a button rather than something that fires on
form load.

### C. Automatic check on form load (rejected)

Run the check whenever an edit form is opened.

**Why not?** A closure walk and zip per destination, on the hot path of
every edit, for information most editors will not look at. It would also
make every form load depend on remote sites being up.

## Decision

**A "Check destinations" control on the entity edit form, on demand,
reusing the preview endpoint.**

Behaviour:

- Renders on entity forms for accounts holding `send content graph to
  staging`, listing destinations the account may dispatch to — the same
  filtering the send form applies, so `protected` destinations stay hidden
  from accounts lacking the permission.
- On request, builds a package for that entity, posts it to the chosen
  destination's preview, and reports one of: **matches**, **differs in
  these fields**, or **not present there**.
- Never writes, never pushes, and does not block saving. It is advice.

**Pull is explicitly out of scope**, and is what the rest of this decision
turns on: without it the widget can say "dev has moved on" but not "let me
take dev's version". That is still worth having — it converts a silent
divergence into a known one before the edit — but it is half the workflow,
and the other half needs a serving endpoint that does not exist.

### Prerequisite

The diff currently computes only for `PlanItemStatus::Conflict`. A check is
most useful precisely where there is no conflict — the destination differs,
nothing has been imported, nobody has been blocked yet. So the diff has to
be computed for `CreateRevision` as well before this is buildable.

That widens the cost: `create_revision` is the common status in a large
package, and serializing every target to diff it would be wasteful on a
five-hundred-entity import. The diff should therefore be computed lazily,
or only when the plan is being produced for a preview rather than an apply.

## Consequences

### Positive

- ADR 0007's convention becomes an affordance at the moment it applies.
- Uses machinery that already exists and is already exercised, rather than
  a new endpoint with a new auth surface.
- The closure walk means it answers for referenced content, which a
  hash-comparison endpoint could not without a closure hash.

### Negative

- **A package build per check.** Fine on a click; the reason it cannot be
  automatic. Large closures will feel slow.
- **The widget can report but not act.** Without pull, the remedy is
  manual, and an editor told "dev differs" may not know what to do next.
- Another surface on the entity form, which is contested space.
- The check depends on the destination being reachable. It has to degrade
  to "could not check" rather than blocking anything.

### Neutral

- Redacted fields report as unchecked, and fields outside the content hash
  are marked rather than hidden — inherited from ADR 0008 and correct here
  for the same reasons.
- The answer is per destination. With several configured, they can
  disagree, and the widget should say so rather than picking one.

### Future Work

- **A package-on-demand endpoint**, which is what pull needs, and which
  would also serve a dev-to-local browse-and-import screen. That is a
  branch of its own: it inverts the trust direction, so a local site would
  hold credentials to read production, and that is a security decision
  rather than a plumbing one.
- A closure hash, if the check ever needs to be cheap enough to run
  automatically. Option A becomes viable with one.

## Validation

The check is a read, so the meaningful test is that it reports the three
states correctly against a destination: identical, differing in named
fields, and absent. A stub client stands in for the destination, as the
dispatcher tests already do.

The prerequisite — diffs on `create_revision` — needs its own test that a
non-conflicting plan still carries field differences, and one that a large
plan does not pay for diffs it was not asked for.

## Open Questions

- Should the check run against every configured destination at once, or one
  chosen from a list? Every destination is more useful and multiplies the
  cost.
- Is "differs" actionable enough without pull, or does the widget have to
  wait for it?
- Does this belong on the entity form at all, or on a tab beside it? The
  form is contested space and this is not part of editing.

## References

- ADR 0007 — the authoring-origin rule this would make operative.
- ADR 0008 — the field-level diff this depends on, and its stage 1
  implementation.
- `AsyncRemoteImportClient::previewAsync()`, `SendEntityForm::renderPreview()`.
