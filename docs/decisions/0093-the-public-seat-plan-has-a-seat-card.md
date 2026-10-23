# ADR-0093: The public seat plan has a seat card, and its profile link is resolved per viewer

**Status:** accepted (2026-10-23, operator; decision log Round 14, D-RES-16,
D-RES-17, D-RES-18; GitLab #624). Amends ADR-0089 in one point (the profile
link is the guest's only in the shared answer) and ADR-0090 in one point (the
label of a booked row is public). Builds on ADR-0004, ADR-0052, ADR-0055,
ADR-0065, ADR-0068 and D-RES-07.

## Context

The public seat plan (the `public-seatplan` block, D-RES-07) shows which places
are free, taken or not available, and since ADR-0089 who sits where for the
people who agreed to be named. All of it is one cached JSON string per event
and plan, the same for every visitor. A visitor learns a place's label and
state from a tooltip or from the list, and nothing more: the read-only scene
ignored a tap.

On 2026-10-23 the operator asked for a card that opens on a click on a seat,
"showing occupation by User + optional row ticket details following privacy
settings on public", with a link to the person's profile page "responsive to
its privacy setting as well", and the seat's label. Three questions followed
from the code, and the operator answered each the same day: the row's label is
shown for **booked rows only**, the profile link is **resolved per viewer**, and
the card is for the **public plan only**.

Two constraints shape the answer:

- The occupancy is a shared string (ADR-0089 §4). A name is in it only because
  it is the same for every viewer. A profile link is not: ADR-0052 gives each
  profile an audience (`public`, `internal` for brand members, `event` for
  people who share a confirmed event), and ADR-0089 §3 printed only the link a
  *guest* may follow, because a guest was the only viewer the shared string
  could stand for. A member who may open more profiles than a guest saw
  handles without links.
- ADR-0090 made rows the console's: the public document has no `seatRows` and no
  `seatRowId`, so a visitor's JSON does not even say that rows exist. A card
  that says "Row ticket, row C" needs one fact from a row, and must not widen
  that.

## Decision

1. **A click or tap on a place opens a card (D-RES-16).** The card shows the
   place's label and category, its state (free, taken, unavailable, "Yours" for
   the viewer's own place, or "Blocked by row ticket"), the occupant's handle
   when the occupancy names the place, and for a place of a booked row "Row
   ticket" with the row's label and the buyer's group name. It is assembled in
   the browser from the answers the plan is already drawn from (`publicSeatplan.ts`,
   `seatCardOf()`): the plan, the occupancy, its names and row blocks, and the
   viewer's own places. It holds nothing of its own, so it cannot say more than
   the tooltip and the list already do — a taken place nobody may be named on is
   "Taken", exactly as before; the group name and the holder of a picked seat
   appear under the same two switches (ADR-0089, D-RES-14).

2. **The label of a booked row is public (D-RES-17).** `PublicRowBlockData`
   gains `rowLabel`. It is read next to the group name in
   `PublicSeatplanReader::buildOccupancy()` by `Support\PublicRowLabels` (two
   batched reads whatever the number of blocks: the claims' row ids, then the
   rows' labels), and printed **whatever the event's names switch says** — a
   row of the hall is not a person. It exists only on a block, and a block exists
   only for a place a row ticket's claim holds, so a row nobody booked is never
   asked for and never named. The plan document keeps its whitelist: no
   `seatRows`, no `seatRowId`, and no row label anywhere in it. This amends
   ADR-0090's "a row is the console's" for booked rows and for the label only.
   A claim, registration or user id, a seat count and a row id still never leave
   the reader.

3. **The profile link is resolved per viewer (D-RES-18).** The shared occupancy
   keeps its guest links, unchanged. A signed-in viewer's browser asks, when a
   card with a handle opens, `GET /my/seatplans/{event}/{plan}/profile-links?handles[]=…`
   (`auth`, `private, no-store`, next to `resources.public-seatplan.mine`), and
   the answer — `{ links: { handle: "/u/handle" | null } }` — replaces the guest
   link for those handles. The rule is the attendee list's: `OpenableProfiles::among($ids,
   $viewer, …)`, Community's `ProfileLinks` for the viewer, one batch. It is
   `public` / brand members / the same confirmed event (ADR-0052), a profile hidden
   by moderation never, nothing while Community is off for the brand. Guests
   never call it; a signed-in viewer's answer is kept for the occupancy it was
   asked for and dropped with it, and when the call fails the guest link stands
   (whatever a guest may open, a member may open too).

4. **The endpoint reveals no one the public payload does not name.** It does not
   look handles up. It reads the handles from the plan's *cached occupancy
   entry* (`PublicSeatplanReader::occupancyBody()`, the very string visitors
   get), intersects them with the request and answers only for those. A handle
   that is not on this plan's names — a person who sits elsewhere, who did not
   opt in, who is not seated at all, or who does not exist — is **absent from the
   answer, not marked "no link"**, so "not on this plan" and "not openable" cannot
   be told apart. The request is bounded (25 handles, 64 characters each), the
   plan must be one the public may see (the same 404 as the plan answers), and a
   named bucket `seatplan-profile-links` throttles it at 60 a minute per account.
   What it tells a viewer about a named person — whether they may open the
   profile — is what following `/u/{handle}` tells them anyway (200 or 404,
   ADR-0051 §7). A handle two `resource_seat_people` rows claim at once (a
   rename in flight; the table has no unique index on `username`) is ambiguous
   and gets no link rather than the wrong person's.

5. **Responsive and keyboard accessible (ADR-0055).** Wide screens (the `sm`
   breakpoint, 640 px, and up) get a popover anchored at the place; narrower ones
   a bottom sheet. Both close on Escape, on their button and on a press outside,
   and give the focus **back to the element they were opened from** (reka would
   look for a trigger that does not exist). The scene's places become reachable
   by keyboard as a grid is: one place is in the tab order (a plan has up to
   ~2000 seats, and none of them is worth a tab press), the arrow keys move it to
   the neighbour on screen (aware of a turned view), Home and End go to the first
   and the last, Enter or Space opens the card, and a ring drawn in the scene
   shows where the focus is (an `outline` on an SVG group is not painted by every
   browser). The image then holds buttons, so its role is a group. The list of
   places, the alternative to the picture, gets a button on each label that opens
   the same card. Design tokens only; English source strings with German entries
   in the du-form where a participant is addressed (ADR-0068).

6. **The console's place panel is unchanged.** `PlanPlaceDetails` is the
   organiser's, reads the console's occupancy and shows real names where the
   capability allows; the card is a second, public thing and shares no data with
   it.

## Alternatives considered

**Put each viewer's link in the shared occupancy.** Rejected: it needs one cached
string per audience (and the audience is the viewer's relation to each profile,
not a small set), which is the viewer-dependent answer D-RES-07 made the block
avoid on purpose, and ADR-0089 rejected for the same reason.

**Ship every named person's profile audience to the browser and decide there.**
Rejected: it publishes each person's `profile_visibility` setting to everyone who
loads the plan, a fact ADR-0052 treats as the owner's. The decision belongs on
the server, for the viewer.

**A per-viewer endpoint that answers for the whole plan** (every named handle at
once). Rejected: up to ~2000 handles resolved for a card that shows one, and a
viewer-wide list of who they may open is more than any card needs. The card asks
for the handles on it (at most a few), once each.

**Let the endpoint look handles up in `resource_seat_people`.** Rejected: any
signed-in account could then ask whether a given handle opted in or has an
openable profile, by trying names. Reading the names from the cached occupancy
bounds the question to what the plan already prints.

**Print the row label whatever the row's state, or add the rows to the public
document.** Rejected by the operator's answer (booked rows only) and by ADR-0090:
an unbooked row is nobody's business on the public page, and a row id in the
document would let a client tell which places are in a row.

**Make every place a tab stop.** Rejected: it would put up to ~2000 stops into the
page's tab order. The list view is the full alternative, and the roving stop gives
the keyboard the plan itself.

**Reuse the console's `PlanPlaceDetails`.** Rejected: it is the organiser's panel
and speaks the console's occupancy (real names, registration links, competition
entries). Sharing a component would share its data, which the public plan must not
have.

## Consequences

- The cached occupancy's ETag changes once, when `rowLabel` first appears on a
  block; `PublicSeatplanResolvedData` gains `profileLinksUrl`, so a guest page
  cached before the change lacks it — the client treats it as optional and a
  member keeps the guest links until the page is re-rendered.
- Anything the card shows must come from the answers the plan is drawn from. A new
  field on the card is a new field on one of those answers, and the same review
  that guards `names` guards it (`.ai/rules/seating.md`). The endpoint reads from
  the same cached string, so a consent that changes (which already bumps
  `seating:{event}`) changes the endpoint's answer on the next read.
- A seat-card endpoint exists for signed-in viewers only; it has no metric. It is
  a read behind `auth` and a throttle, and a refusal (401, 404, 422, 429) is the
  ordinary kind; there is no process behind it that could fail silently.
- The generated types gain `PublicSeatProfileLinksData`; the tests
  pin the visibility matrix (public, brand member, same event, stranger,
  moderated-hidden), the omission of handles that are not on the plan, the throttle
  and the query count.
