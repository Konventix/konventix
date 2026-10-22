# Entrance checkpoints on plan stations — design

> Written 2026-10-22 (decision log Round 12, D-ADM-09). Release 0.35.0,
> slice #620, independent of the row-ticket and payment-method slices.
> Ships on `feat/0-35-0-plan-rows` with the rest of the 0.35.0 design.

## 1. What this builds

An entrance checkpoint (a door of Admission) may name **the station of its
event's plan it stands at**. The Checkpoints tab and the entrance device then
say where on the plan the door is, and the console links to the plan view at
that station.

## 2. What already exists (verified 2026-10-22 on origin/develop 27eff9fc)

- **Stations** (ADR-0086, D-RES-01) are plan elements of Resources with a
  `StationType` (`checkin`, `infopoint`, `tournament_desk`, `coffee_bar`,
  `pickup`), announced after every relevant change as `StationChanged`
  (`stationId, planId, eventId, brandId, name, type, active, published,
  removed`); `resources:replay-stations` re-announces every live one. Other
  modules keep their own read model (ADR-0086 point 4). Commerce does
  (`ProjectEventStation` → `commerce_event_stations`, one upsert by station
  id, a removed station keeps its row with `removed` set).
- **Checkpoints** (Admission): `checkpoints` (`event_id`, `name`, `kind`
  door|console, `hands_over_pickups`), edited in the Checkpoints tab
  (`SaveCheckpoint`, `admission.manage-checkpoints`), offered to devices by
  `Checkpoint::doors()`, and sent to a device in the entrance delta feed
  (`checkpoint.hands_over_pickups`, ADR-0087 point 10). Nothing in Admission
  knows a station. ADR-0087 point 10 kept the pickup flag Admission's own:
  "what the devices there are trusted with", while the pickup station is
  "where the shop tells guests to go".
- The organiser's plan view takes `?station=<id>` and turns to that station
  as its viewpoint (D-RES-03).

## 3. Design

- **Read model.** `admission_event_stations` — primary key the station id,
  `brand_id`, `event_id`, `plan_id`, `name`, `type`, `active`, `published`,
  `removed`. Written only by `Listeners\ProjectEventStation`
  (Admission's own) from `StationChanged`: found **by the station id alone**
  (the #589/#605 lesson — never by more columns than the unique key), one
  upsert, the payload's brand, a rival insert absorbed in a savepoint, a
  redelivery or a replay changing nothing. Ungated, like every projection;
  `resources:replay-stations` backfills.
- **Binding.** `checkpoints.station_id` (nullable ULID, no FK). `SaveCheckpoint`
  takes `stationId`: a door only (never the console checkpoint), a station of
  the checkpoint's own event that is published, active and not removed when
  it is chosen; null clears it. Several checkpoints may share a station (two
  lanes at one desk); a checkpoint has at most one.
- **Later changes.** A renamed station renames everywhere at once (the read
  model is read live). A station that is withdrawn, switched off or removed
  keeps the binding; the tab says "no longer on the plan" and the device shows
  nothing, until the organiser rebinds or the station comes back.
- **Checkpoints tab.** A "Station" select (the event's stations on offer,
  check-in and pickup first) and a column with the station's name and type
  and a "Show on plan" link to `admin/events/{event}/seating/plan?station=…`
  (the plan view guards itself with `resources.view-resources`, ADR-0065 §2's
  rule for a link whose target has its own gate).
- **Device.** The delta feed's `checkpoint` gains `station: { name, type } |
  null` (no ids beyond what the device has, nothing personal); the entrance
  app shows "Station: Einlass Nord (Check-in)" in its header and settings. No
  plan picture on the device: it has no plan access, and a public plan
  exists only for publicly listed events.
- **Pickup** (interpretation I-CK1, to confirm). Binding a checkpoint to a
  `pickup` station does **not** imply `hands_over_pickups`: ADR-0087 point 10
  keeps trust (the flag) and guidance (the station) apart. The tab shows a
  hint with one click when a checkpoint at a pickup station does not hand
  over pickups, and when one that hands over sits at no pickup station.
  The alternative — the station implying the flag — would let a plan edit
  change what door devices may do.

## 4. Testing

Projection: create, rename, withdraw, remove, replay, redelivery, rival
insert, foreign brand. Binding: a station of another event or brand, a
removed or inactive one, the console checkpoint — refused; clearing; two
checkpoints on one station. Tab: column, link, hints. Delta: `station` present,
null when unbound or gone. GDPR: nothing personal.

## 5. Out of scope

A plan picture on the device, choosing a checkpoint by tapping the plan,
stations that create checkpoints, the pickup flag following the station.
