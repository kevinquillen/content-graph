# Decision 0006: Deletions are selected, not queued

**Status:** accepted
**Date:** 2026-08-06
**Owner:** content_graph maintainers
**Affects:** `modules/content_graph_staging/` submodule

## Context

ADR 0005 makes a deletion promotable: it travels as Trash state on an
entity that still exists. That leaves a separate, purely operational
question — how does an operator *choose* a deletion to send?

The obstacle is narrow and real. A trashed entity disappears from
`/admin/content` and from every list an editor selects content in,
because Trash's storage handler filters it out. You cannot tick a
checkbox next to something you cannot see. Ordinary promotion is
operator-driven everywhere else in this module; deletion had no
equivalent affordance.

Note that this only bites for **standalone** deletions. A trashed
entity referenced by something being pushed already travels with it,
because the closure walk sees trashed entities.

## Decision Drivers

- Deletion is the one promotion that cannot be undone by pushing again,
  so it should not happen without someone choosing it.
- It should be one package and one push, not a separate workflow.
- Whatever ships must be visible to the operator before it ships.
- The mechanism should not require patching Trash.

## Considered Options

### A. An outbox with per-destination cursors (built, then removed)

Record every trash and restore into a table; on the next dispatch to a
given destination, append everything accumulated since that
destination's cursor; advance the cursor from cron once the remote
import reports completion.

**Why not?** It solves the visibility problem indirectly and pays for
it three times over.

- **The operator stops choosing.** Sending one page silently shipped
  every deletion accumulated since the last push to that destination.
  The preview showed them, if read.
- **It cost two tables, a cursor per destination, a cron poller, a
  two-phase acknowledge protocol and an `--include-pending-trash` flag
  on every dispatch entry point.**
- **It created a feedback loop.** Applying a package fires Trash's
  hooks deliberately (ADR 0005), so integrations see a promoted
  deletion as they see a local one. The outbox listened to those hooks,
  so a target recorded every *imported* deletion as its own and queued
  it to go straight back out. Between two sites that each dispatch to
  the other, it never stops. Closing it needed a request-scoped
  "am I importing" flag that existed for no other reason.

### B. Views Bulk Operations over the projection (rejected)

Expose `content_graph_entity` to Views, filter `trashed = 1`, attach
the existing VBO action.

**Why not?** VBO's model is entity-centric: it resolves rows to
entities and applies entity-typed action plugins.
`content_graph_entity` is a projection table, not an entity type, so
every row needs a load to become actionable — and trashed rows need a
trash-aware load specifically. "Select all across pages" makes it
worse. The projection is still exposed to Views, which is useful for
*seeing* what is trashed; it is just not the selection mechanism.

### C. Ship a saved `trash_<entity_type>` view (rejected)

`TrashController::renderView()` defers to a saved view of that name if
one exists, which is a deliberate override point.

**Why not?** It works, but it means shipping and maintaining a view per
trash-enabled entity type, and a site that later enables Trash for
media or terms silently gets no send action until someone notices.
Superseded by option D, which needs no view config at all.

### D. A bulk action that hands off to a confirmation form (chosen)

## Decision

Deletions are dispatched by selecting them on the trash listing at
`/admin/content/trash` and choosing a destination from the bulk
operations dropdown. Nothing is queued and nothing is automatic.

Three properties of that listing determine the implementation:

1. It is a View, but it uses **core's** `BulkForm`, not VBO. Core's
   bulk form offers `action` **config entities**, not plugins — a
   plugin nothing has instantiated as config does not appear.
2. Core's bulk form has no *inline* configuration step, but it does have
   a documented hand-off: an action declaring `confirm_form_route_name`
   is executed and then redirected away from, which is how core's own
   `DeleteAction` works. So "which destination" is asked on a form, not
   baked into a plugin.
3. Trash hardcodes the bulk form's `selected_actions` to its own
   restore and purge actions, filtering out everything else.

So: **one action config entity per entity type**, carrying no
destination at all. It stores the selection and lets core redirect to a
confirmation form, which asks where to send and dispatches.
`hook_trash_views_build()` appends it to `selected_actions` — Trash
invokes that hook last, once the handler exists, so the list is
extended rather than rebuilt.

One per entity type is core's constraint, not a choice: `BulkForm`
filters offered actions by `$action->getType() == $entity_type`, so a
single action cannot serve two listings. The existing promotion action
was already derived that way, so sending a deletion costs exactly what
sending anything else costs.

Views Bulk Operations honours `confirm_form_route_name` too, so
`/admin/content` lands on the same form. Both surfaces are identical,
and the action no longer carries a configuration form of its own.

The action extends `ViewsBulkOperationsActionBase` rather than core's
`ActionBase`, because VBO **removes** any action declaring
`confirm_form_route_name` unless it implements
`ViewsBulkOperationsActionInterface` — core sometimes abuses that key to
bolt a configuration form onto an action, and VBO filters those out
wholesale. Extending core's base made the plugin vanish from VBO
entirely: from the View UI's action list, and from the saved view already
referencing it, which then failed to load the plugin at all.

### Correction, recorded rather than rewritten

The first implementation of this decision generated **one action per
destination per entity type**, on the stated grounds that core's bulk
form "executes immediately with no configuration step, so the
destination has to be settled before the operator sees the dropdown".
That premise was wrong, and the cost of it was N x M config entities —
ten on the reference project, where three were needed.

`confirm_form_route_name` is the mechanism that was missed. It is not
obscure: core's `DeleteAction` uses it, and it is what every
"delete these, are you sure?" flow in Drupal is built on. Kept here
because the wrong version shipped briefly, and because the failure was
one of not looking rather than of judgement between known options.

## Consequences

### Positive

- The operator chooses. A deletion reaches another environment because
  somebody selected it, like every other promotion.
- One package, one push — deletions and live content in the same
  dispatch if selected together.
- The echo loop is **structurally impossible** rather than guarded
  against, which is the better property.
- Net deletion of code: two tables, the cursors, the cron poller, the
  acknowledger and the import-context flag all go.
- Uses Trash's documented extension point. No patch, no saved views, no
  reaching into an unsaved view's internals.

### Negative

- **Nothing is automatic.** An operator who forgets to send a deletion
  leaves the target stale, and nothing reminds them. This is the real
  cost of the decision and it is accepted deliberately: for an
  operation that cannot be undone by pushing again, forgetting is a
  better failure than shipping something unintended.
- M config entities exist on the site, one per dispatchable entity type.
  The multiplier is core's and cannot be avoided while core's bulk form
  matches actions to listings by entity type.
- Depends on Trash continuing to invoke `hook_trash_views_build()`
  after adding its fields. If that ordering changed, the actions would
  stop appearing — visibly, not silently.
- **Couples this module to Views Bulk Operations at the class level**,
  not merely as an `info.yml` dependency. The plugin now fatals on
  discovery if VBO is removed, rather than degrading. Accepted
  deliberately: VBO is critical to this project's editorial workflow, so
  the coupling costs nothing it was not already paying, and the
  alternative is the per-destination multiplication this decision exists
  to remove.

### Neutral

- Scoped to entity types that are **both** trash-enabled and graphed by
  content_graph. The two settings disagree routinely — path aliases and
  menu links are trashable but deliberately outside the graph, so an
  action for them would offer a dispatch that fails at traversal.
- Generated IDs deliberately avoid the `_restore_action` and
  `_purge_action` suffixes, which Trash strips from every non-trash
  view.
- Reuses the existing `send content graph to staging` permission; the
  `dispatch to protected destinations` check in the dispatcher still
  applies.

### Future Work

- A deletion-specific permission, if governance warrants separating
  "may promote content" from "may promote deletions". Deferred because
  it is a live-site migration step — nobody can send a deletion until
  it is granted.
- If automatic dispatch is ever wanted, the import-context primitive
  that made it safe is recoverable from history.

## Implementation Notes

- The dispatcher's root access check loads through `TrashAwareLoader`.
  It verifies the operator may view each root, and an ordinary load
  cannot see a trashed entity, so every promoted deletion failed there
  with "Root not found" for content the operator had just selected. The
  package builder already loaded this way; only the access check had
  been missed.
- Kernel tests must enable `views_bulk_operations` explicitly. They name
  their modules and do not inherit `info.yml` dependencies, so the
  plugin does not autoload without it — the same trap that makes
  `trash.manager` an optional service reference.
- `SendActionSynchronizer` reconciles the actions against the two config
  objects that decide them, driven by a config-save subscriber, because
  the set is derived rather than stored and nothing else would notice a
  change. `SelectionStore` carries the selection across the redirect,
  reading VBO's tempstore when the form was reached from there and its
  own when it was reached from core's bulk form.
- Destination order still matters: the collection page is drag-sortable
  and the form's select follows it, so the first option is the one
  chosen by accident. `ConfigEntityBase::sort()` reads a `weight`
  property without further help.
- Action plugin configuration needs a config schema keyed
  `action.configuration.content_graph_staging_send:*` — one entry
  covering every derivative — or the first save fails with
  "configuration missing schema".
- `trash.manager` is injected as an **optional** service reference
  despite Trash being a hard dependency of the module, because kernel
  tests that name `content_graph_staging` without naming `trash` would
  otherwise fail container compilation.
- Trash sets the trash context to `ignore` for views carrying a delete
  condition, so core's bulk form can resolve trashed entities at
  submit. Its `reorderTrashBulkFormActions()` only reorders and does
  not filter, so appended actions survive render.
- `update_10003` drops the outbox tables and columns. `update_10004`
  generates actions for destinations configured before they existed,
  which nothing would otherwise prompt an operator to do.

## Validation

`DestinationActionSynchronizerTest`, 5 kernel tests: an action appears
when a destination is saved and disappears when it is deleted; the
destination is baked into the stored configuration; reordering
destinations reorders the actions; actions are scoped to trash-enabled
types; generated IDs avoid the suffixes Trash strips.

## Open Questions

- Whether operators actually remember to send deletions, or whether the
  absence of automation proves to be a practical problem. This is the
  decision most worth revisiting after real use.

## References

- ADR 0005 — deletion promotes as Trash state.
- ADR 0003 — remote dispatch design.
- `hook_trash_views_build()` in `trash.api.php`.
- Trash issue that surfaced the hook:
  https://www.drupal.org/project/trash/issues/3612661
