# ADR-0086: Stations are plan elements — a point with a name, a type and a heading

**Status:** accepted (2026-10-21, operator interview of release 0.34.0,
decision D-RES-01 in `docs/inventory/decision-log.md` Round 11; GitLab #567).
Extends ADR-0060 (the plan is a document projected into `resources`); serves
D-RES-02 and D-RES-03 (the seat plan's point of view, F3) and D-COM-25 (the
pickup point of an event, F5).

## Context

Two features of 0.34.0 need to say "here is a place on the hall plan that is
not a seat": the organiser's rotated seat plan looks from a check-in desk, an
infopoint or a coffee bar along the way it faces (F3), and the shop's pickup
orders are collected at a pickup point of the event (F5). The briefs of both
assumed stations already existed. They exist nowhere in the code; the seating
design deferred them (`docs/superpowers/specs/2026-09-10-seating-design.md`
§14) and Admission's `Checkpoint` (door or console) is something else — a
device's binding, with no position on a plan.

Both features want the same thing, and it is small: a name, a kind, a place
on the plan, the way it faces, and a switch. Building it twice — a heading
table for the point of view and a pickup-point table for the shop — would give
an operator two things to draw and keep in step. The plan already has a
document the operator draws in, a version history, a conflict-free save and a
projection that other readers consume; a station belongs in it.

## Decision

1. **`station` is a new `ElementKind` of `konventix.plan/v1`.** The rule at
   `ElementKind` — "additive: a new kind is a new case plus its fields on
   `PlanElementData`, never a schema break" — applies as written: the schema
   string stays `konventix.plan/v1`, no migration of stored documents, and a
   document written before stations existed validates, saves and exports as
   before (the two new fields are optional on the wire and export as `null`).
   A station uses:
   - `label` — its **name** (required, at most 255 characters);
   - `stationType` — a new `StationType` enum: `checkin`, `infopoint`,
     `tournament_desk`, `coffee_bar`, `pickup`. Additive like `ElementKind`:
     a new type is a case, a label and an icon;
   - `x`, `y` — its position in millimetres, relative to its parent like every
     element;
   - `rotation` — its **heading** (point 2);
   - `active` — whether it is in use; `null` reads as active, so a hand-written
     document may omit it;
   - `shape` — a `point` (required: a station's position is its origin, and a
     rectangle's origin is a corner).

   Where it may sit: at the root or in a zone. Not in a group, because
   regenerating a group replaces its children; not inside another station,
   a place or a fixture. An annotation may sit under a station
   (annotations may sit anywhere). `PlanElementData` validates shape,
   `PlanInvariants::check()` the rules above (name, type, point, parent) and
   `checkInvariants()` in the editor mirrors them with the same keys.

2. **Heading is defined once, here.** A heading is an angle in degrees,
   **clockwise from the top edge of the plan as drawn** — towards smaller
   `y`. 0 looks up, 90 looks right (towards larger `x`), 180 looks down, 270
   looks left. That is SVG's `rotate()` in the Y-down plan applied to an arrow
   that points up, so the document's existing `rotation` *is* the heading and
   no new field is needed. The heading a reader uses is the **world heading**:
   the station's own rotation plus the rotation of every ancestor, normalised
   to `[0, 360)` and rounded to two decimals
   (`Plans\StationProjector::heading()`; the client twin is `stations.ts`, and
   the two are kept in step by tests on the same cases). The point of view (F3,
   D-RES-02: quarter turns only) turns the picture so the heading points to the
   top of the screen; choosing the nearest quarter turn is that feature's
   decision, not the projection's.

3. **`resource_stations` is the projection, written like places.** One row per
   station element, the row's id the element's id: `brand_id`, `plan_id`,
   `event_id` (copied from the plan so "the stations of an event" is one
   indexed read), `name`, `type`, the **world** position `x_mm`, `y_mm`
   (integer millimetres) and `heading_degrees`, `active`, `is_published` and
   `deleted_at` (`SoftDeletes`: a removed station keeps its id, so a consumer
   that remembered it can be told it is gone). `SavePlan` projects the
   document's stations in the same transaction as the places, under the same
   plan row lock, through `Plans\StationProjector` — the only writer.
   `PublishPlan` and `UnpublishPlan` carry the plan's state onto the rows, as
   they do for places (`is_published` is the plan's state copied, design
   §4.2). This is "projected on publish like places" (D-RES-01): a draft plan
   has its stations rows too (the console shows what the editor drew), and a
   station is **offered** — to a person, to the shop — only while it is
   published, active and not deleted (`Station::scopeAvailable()`).
   Geometry stays in the document; the row carries only what a reader needs
   without parsing it. A station id that already exists under another plan or
   another brand is refused with a 422 on `document.elements.<n>.id`, like a
   place id, so a copied document cannot take over the row of the plan it was
   copied from.

4. **Other modules learn about stations from one event.** `StationChanged`
   carries the whole standing — `stationId`, `planId`, `eventId`, `brandId`,
   `name`, `type`, `active`, `published`, `removed` — scalars and ULIDs only
   (ADR-0004), dispatched after the commit through `AfterCommit` (nothing on a
   refused or rolled-back save). It is announced when a station appears, comes
   back, is renamed, is retyped, is switched on or off, leaves the document,
   or when its plan is published or withdrawn. A move or a turn is a Resources
   matter and announces nothing. A consumer keeps its read model with one
   upsert keyed by `stationId`; `resources:replay-stations` announces every
   live station again for one that was installed late (the shape of
   `resources:replay-seats`). Commerce's pickup point (D-COM-25) is a station
   with `type = pickup` that is `published && active && !removed`; **how many**
   such stations an event may have is Commerce's rule (D-COM-25: one active
   pickup point per event, the model allows more later) and is not enforced by
   Resources.

5. **Reads inside Resources go through a Query.** `EventStationsQuery`
   (capability `view-resources`, narrowed to the console scope) lists the
   stations of an event by name, optionally of one type and optionally only
   those on offer. The organiser's plan view (F3) and the public plan block
   (F2, D-RES-07, which shows stations) read through it or through a cached
   lazy endpoint of their own; no other module imports `Station`.

6. **Stations are not personal data and not availability.** Nothing about a
   station names a person; the public picker may draw them (F2 decides how).
   They are not rows of `resources`, so no availability map, no occupancy
   map, no claim, no booking and no neighbour computation ever sees them.

7. **The editor.** A station tool (key `T`) places a station of the chosen
   type, named after its type, at the root; the inspector edits name, type,
   heading (a number, four quick buttons and the direction in words) and the
   active switch. `PlanStation.vue` draws it — a disc with the type's icon, the
   name once labels are legible, an arrow that turns by the world heading —
   from `PlanBackdrop.vue`; a switched-off station is muted and dashed and
   says "Inactive" in its tooltip, and the type is told by its icon, never by
   colour alone (BFSG).

## Alternatives considered

**A `stations` table of its own, edited in a console page.** Two things to
draw (the plan and the list), a position that can disagree with the plan, and
no version history or undo. Rejected: the plan document already does all of it.

**A heading stored as a quarter-turn or a compass word.** Rejected: the point
of view is quarter turns by decision (D-RES-02), but a station may face a
diagonal door and the print of a view should not lose that; the projection
keeps the angle and lets the view round it.

**Admission's `Checkpoint` with a new `pickup` kind (the F5 report's
suggestion).** A checkpoint has no position on the plan and belongs to a
device; the pickup point of an event is where something stands, not what a
scanner is bound to. Rejected by D-RES-01.

**One event per plan with a list of stations in the payload.** Rejected: a
payload with a list is neither an id nor a scalar, and one event per station
makes the consumer's projection a plain upsert.

## Consequences

- A stored document that contains a station cannot be read by code older than
  this change (the kind is unknown to its validation). Rolling back past the
  release needs the stations removed first; exports of plans with stations do
  not import into older instances.
- Every exported element gains two keys, `stationType` and `active`, `null`
  for everything but stations; the committed example document is unchanged and
  imports as before, a re-export of it carries the nulls.
- `resource_stations` is derived and can be rebuilt by saving the plan again.
  The heading definition of point 2 is a contract F3 builds on; changing it
  later is a breaking change for the point of view.
- No new metric: station saves go through `SavePlan` and are counted by
  `resource_plan_saves_total`, the projection has no sweep and no queue, and
  nothing can fail silently that the save does not already refuse (ADR-0059).
- Resources keeps its own pickup-point-shaped data (`type = pickup`) without
  knowing why. The two-pickup-points question and the shop's reading of
  "published and active" are F5's to settle in wave 2.
