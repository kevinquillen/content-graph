# Decision 0009: Check destinations, and pull from them, over one channel

**Status:** proposed
**Date:** 2026-08-09
**Owner:** content_graph maintainers
**Affects:** `content_graph_staging`; `content_graph_remote`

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

- A diff for any status other than `conflict`. An entity that simply
  differs, or that the destination has never imported, plans as
  `create_revision` with no differences attached.
- Any endpoint that **serves** a package. Every `content_graph_remote`
  route receives one.

  That last point needs qualifying, and the qualification changed this
  decision. The preview response already carries the target's own field
  values back to the source, inside each conflicting item's diff. It is a
  one-way content channel from target to source that exists today — for
  differing fields only, truncated to 500 characters by
  `PayloadDiff::toArray()`, but real.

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

### D. Pull via a new serving endpoint (rejected in favour of E)

`GET /content-graph/entity/{type}/{uuid}/package` returning a package the
source can apply locally.

**Why not?** It is the obvious design and it duplicates something that
already works. A new route means new auth, a new permission, and its own
redaction handling — and getting redaction wrong on a *serving* endpoint
leaks content rather than merely reporting it oddly.

### E. Pull by widening the preview response (chosen)

Return untruncated values for differing fields, and apply them locally.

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

**Pull is in scope, over the same channel.** The check tells an editor that
a destination has moved on; without a way to take that version, the remedy
is retyping. That is tolerable for a title and impossible for structured
content — a paragraph tree or a Site Studio `json_values` blob cannot be
hand-copied into a form, and those are most of what matters on this
project.

So the same preview response that reports a difference also carries the
values needed to resolve it. Pulling means asking for them untruncated and
writing them locally, rather than building a route that serves packages.

**This is a trust decision and has to be made as one.** Widening the
preview response means a source site can read a target's content. That is
exactly what "reversed auth" meant in earlier discussion — the difference
is that arriving at it this way requires no new endpoint and no new
permission, so it could be slid into without anyone deciding. It should
not be. The saving is real, but it is a saving of ceremony, not of
consequence.

Two properties make the widened response the better shape anyway:

- **Redaction is already correct on it.** `PayloadDiffer` reports a
  redacted field as unchecked rather than comparing it, so sensitive values
  never enter the response. A serving endpoint would have to reimplement
  that, and would be leaking content rather than mis-reporting it if it got
  it wrong.
- **It cannot serve what the diff does not cover.** The response carries
  only fields that differ, which is the minimum a pull needs. A package
  endpoint would return everything, including what the source already has.

### Reporting the three states

A check answers with one of three, which the planner already distinguishes
and which mean different things to an editor:

- **`skip_identical`** — the copies match.
- **`create_revision`** — yours differs, and the destination has not been
  edited since it last imported. A push would apply cleanly.
- **`conflict`** — the destination was edited independently. A push is
  refused.

Only the third needs resolving. Reporting all three matters because "you
are ahead, and it is safe to push" is the answer most of the time, and a
widget that only speaks up on conflict cannot say it.

### Re-applying local changes after a pull

Pulling replaces local values with the destination's, which discards
whatever the editor had changed. Re-applying their work afterwards is a
three-way merge, and unlike the push case in ADR 0008 the ancestor exists:

- `content_graph_import_log.imported_hash` records the state the two sites
  last agreed on.
- `content_graph_revision.revision_hash` is stored per revision and
  indexed, so that state identifies **which local revision** it was.

So the base is a lookup rather than a reconstruction, and per field:

| base vs destination | base vs local | outcome |
| --- | --- | --- |
| same | changed | keep the local change |
| changed | same | take the destination's |
| changed | changed | genuine conflict, ask |

Which is git's merge, per field rather than per line.

Three limits, and the third is the one that decides whether this is worth
building:

- **It needs shared history.** If the local site never imported this entity
  from that destination there is no ancestor and no merge — only replace or
  abandon.
- **Field granularity only.** Both sides editing the same body field is a
  conflict this cannot resolve, because merging *within* a value is the
  line-level merge that has no equivalent for a rich text field.
- **Structured fields are the case it handles worst.** For paragraphs,
  layout data or Site Studio `json_values`, "both changed" is the likely
  outcome and merging inside the value is not tractable. Those degrade to
  asking the editor — and on this project they are most of the content
  anyone would want this for.

### Assets are not covered, and that has to be said plainly

A pull brings down structure, not bytes. The preview is built from a
package and so covers the whole closure — the node, its paragraphs, the
media entity, the file entity — and pulling over that channel would bring
every one of their field values. Which is the point: hand-copying a
paragraph tree is impossible, pulling one is just more rows in the same
response.

But the response is JSON, and there is no path in it for binary. A pulled
file entity would arrive holding a `uri` the local site has no bytes for.
That fails as a **broken** image rather than a missing one, which is worse,
because it looks like the pull worked.

This is not a gap to close here. ADR 0001 already decided that asset bytes
are an operator concern synced out of band — rsync, S3, platform tooling —
and for a dev-to-local pull the conventional answer is `stage_file_proxy`,
which fetches a missing file from the remote on first request. Not
currently installed on this project.

Recorded because the failure is silent-looking and would be reported as a
bug in the pull feature rather than as a missing dependency. Whatever ships
should say so at the point of pulling, not leave it to be discovered.

Note that `/content-graph/assets/probe` exists but points the other way: it
asks a destination whether it already holds an asset, before a push. There
is nothing that serves bytes.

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

### Rendering the differences

The comparison is structural and already exists: `PayloadDiffer` compares
two serialized payloads and is fast because it is array work. What it does
not do is show *where* a long value differs, and two separate things are
missing:

- **Within a text value.** `sebastian/diff` does line and word level
  comparison and is already vendored — Drupal core requires it, not only
  PHPUnit — so it needs no new dependency.
- **Within a JSON value.** For Site Studio's `json_values` or layout data,
  "these blobs differ" is useless and "componentId changed from cpt_hero to
  cpt_banner" is the answer. That is a recursive walk of the decoded value,
  the same shape `PayloadDiffer` already does one level up.

**`drupal/diff` was considered and is not a fit.** It compares two
revisions of the same entity on one site; here one side is a serialized
array from another site, so using it would mean hydrating the payload into
an unsaved entity first — reference rehydration included, which can
legitimately fail cross-site. Its `FieldDiffBuilder` renderers are the
attractive part and remain worth revisiting if hand-rolled output proves
unreadable, but they assume identical field definitions on both sides,
which cross-site is exactly what structural preflight exists to check.

### Future Work

- **A browse-and-import screen** for pulling content a source does not yet
  have — dev to local, by search rather than by uuid. The widened preview
  response does not cover it, because previewing requires already holding
  the entity. That needs the serving endpoint option D rejected, and it is
  a branch of its own.
- A closure hash, if the check ever needs to be cheap enough to run
  automatically. Option A becomes viable with one.
- **Synchronous push.** `/content-graph/import` already applies inline and
  returns its report, so push-and-it-is-applied-or-refused exists at the
  protocol level; the dispatcher simply uses the async endpoint instead.
  Making that the default would give git-like immediacy, and the reason it
  is not the default is that package size is unbounded — a large closure
  holds the HTTP request open for the whole apply. Probably a threshold:
  synchronous below it, async above. Worth deciding only once pull exists,
  since a push that is refused immediately is only useful if the fix is
  immediate too.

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
- Does this belong on the entity form at all, or on a tab beside it? The
  form is contested space and this is not part of editing.
- **Does a pull overwrite the local entity, or land as a new revision?**
  Overwriting loses an in-progress edit. A new revision is safer and leaves
  the editor to choose, but means the pull does not visibly do anything
  until they look at revisions. Git replays local work on top; there is no
  equivalent here, and pretending otherwise would be the merge that ADR
  0008 rejects.
- **Should pulling be permitted separately from pushing?** They are the
  same credentials today. An account that may send content to production is
  not obviously one that may read production content back.

## References

- ADR 0007 — the authoring-origin rule this would make operative.
- ADR 0008 — the field-level diff this depends on, and its stage 1
  implementation.
- `AsyncRemoteImportClient::previewAsync()`, `SendEntityForm::renderPreview()`.
