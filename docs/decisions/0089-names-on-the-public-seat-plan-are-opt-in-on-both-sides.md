# ADR-0089: Names on the public seat plan are opt-in on both sides

**Status:** accepted (2026-10-22; decision log Round 11, D-RES-08; #606).
Amends ADR-0064 in its shape: the same two switches, both default off, both
required, assembled from contract events — for a second disclosure, the place
a person will sit. Relies on ADR-0065 (what a public page prints), ADR-0052
(profile visibility), ADR-0004 (modules read each other's data only through
events) and D-RES-07 (the public seat plan). §2 is narrowed by ADR-0090: an
unpicked place of a row ticket's row names nobody, not the claim's registrant.

## Context

D-RES-07 put a read-only seat plan on a brand's public pages: which places are
free, taken or not available, from two cached JSON answers that are the same
for every visitor and carry no identity by construction. D-RES-08 asks for the
next step the LAN-party habit wants — "who is sitting there" — and settles that
it is **opt-in, default off**.

ADR-0064 solved the neighbouring problem for the attendee list and its reasons
carry over, harder. A place says *where* somebody will be for a weekend, which
a roster does not; a person who agreed to be listed as coming to an event
(`listed_in_attendees`) has not agreed to be found at a table. And ADR-0064
rejected reusing `profile_visibility` for exactly the shape of this question: a
public profile says "you may look me up", not "put me on a map".

Three constraints from the code make the answer more than a column:

- The two public answers are cached strings shared by every viewer
  (`seating:{event}` in `BrandCache`, `Cache-Control: public`). A name in one
  is a name every visitor reads until the entry is replaced, so a consent that
  changes must replace the entry, and a name must never be derived from the
  viewer.
- Resources draws the plan and may not read Identity's `users` or Event's
  `events` (ADR-0004).
- ADR-0065: a public page prints the handle, never the real name, and the real
  name is not even in its props.

## Decision

1. **Two consents, both default off, both required.** The **person** opts in
   with `users.show_seat_publicly` ("Show my username on the seating plan"), an
   operator-wide checkbox in the profile settings beside the attendee-list one.
   It is a consent of its own — neither `listed_in_attendees` nor
   `profile_visibility` implies it, and each can be on without the others. The
   **event** allows it with `events.seat_names_public`, a checkbox in the event
   editor under the attendee list. A place carries a name only when both are in.
   A person who has not agreed sits on a place that reads "taken", exactly as
   before.

2. **Whose name is on a place** is the rule the organiser's own plan view uses
   (`PlanConsoleReader::occupancy()`), so a seat never names one person and
   shows another's team: the holder of the ticket the booking is bound to, else
   the registrant of the claim. A ticket handed to a friend names the friend and
   the buyer's consent is not the friend's. Only a **confirmed** booking names
   anybody (a hold is provisional and lapses), and an orga reservation is never
   named.

3. **What is printed is the handle** (ADR-0065): `users.username` as the person
   chose it, shown as `@username`. Never the display name, the e-mail, any other
   field of the account or an id of one, in the answer or anywhere in the page's
   props. A person with **no handle** — never told to Resources, or erased —
   gets no entry at all, never a placeholder that could be matched to somebody.
   The profile link (`/u/{username}`, ADR-0051 §7) is added only where
   Community is active for the brand **and a visitor with no account may open
   the profile** (`Platform\Users\OpenableProfiles`, asked for no viewer): the
   answer is shared, so it is the guest's, and a link that would 404 is not
   printed (ADR-0065 §2).

4. **The names are part of the cached occupancy and of nothing else.**
   `PublicSeatplanOccupancyData` gains `namesEnabled` (the event's switch alone,
   so the page can say names are on before anybody has agreed) and `names`
   (place id → `{ username, profileUrl }`). They are built in the same entry, from
   the same state and under the same TTL as the occupancy, so a name cannot
   outlive the seat it names — a place that changes hands loses it in the same
   few seconds, which a longer-lived answer of their own would not guarantee. The
   plan answer, the block's props and the page and guest caches never carry a
   name, and with the event's switch off nothing about who sits where is even
   read.

5. **Resources learns both consents from contract events.** The person's travels
   on `UserProfileUpdated` as `showSeatPublicly`, appended last with a default of
   `false`: a payload that does not mention the consent withholds it, and every
   dispatch site in Identity passes it. Resources projects it with the handle
   into `resource_seat_people` (keyed by the account's ULID, no brand — accounts
   are operator-wide; a row only for a person who opted in at some point or was
   erased — since the amendment below, a row for every account). The event's travels as `EventSeatNamesPolicyChanged` — the complete
   current value, at creation and on every change, restated by
   `event:replay-details` — and is projected into
   `resource_event_windows.seat_names_public`. Both projections are ungated, like
   every read model. Nothing is backfilled: both columns start false for
   everybody.

6. **Whatever changes who may be printed bumps `seating:{event}` after commit**
   (a scope of `BrandCache`, the P0 invalidation pattern): the event's switch
   either way, a person's opt-in, withdrawal or new handle (and only those — a
   profile save that changes nothing visible bumps nothing), an erasure and an
   account merge. The events to bump are those the person holds a place in, found
   through Resources' own copies (`resource_admissions.holder_user_id`,
   `resource_claims.registrant_user_id`). The bump replaces the key, so the old
   string is unreachable at once and **withdrawing a consent takes effect on the
   next read**; what a browser or proxy already holds can outlive it by the
   occupancy answer's `max-age` of ten seconds, the same bound a withdrawn plan
   has.

7. **Erasure removes the name immediately and for good.** Resources'
   GDPR handler tombstones the person's row first (handle and consent cleared,
   `anonymized_at` set) — before it unlinks their claims and tickets, which are
   how their events are found — and bumps those events; `UserAnonymized` does
   the same through `ForgetAnonymizedSeatPerson`, so an anonymization that
   reaches Resources by event alone is covered and the order of the two does not
   matter. The projection never revives a tombstone: an event in flight when the
   erasure landed, or `identity:replay-profiles`, cannot give the name back. The
   merged-away account of an account merge is tombstoned the same way; the places
   move to the surviving account, whose consent alone decides.

8. **The data export lists the person's own row** (`public_seat_name`: handle and
   choice), and anonymization resets `show_seat_publicly` to false with
   `listed_in_attendees`.

### Amendment 2026-11-21 (#817): handles among an event's attendees

At SX31 the match page's seat plan link (#815) ringed 9 of 26 Wingman players:
only those who had opted in. The operator asked for every attendee to find
every other one, by handle, without real names, and announced it at the event.
Overwriting each person's `show_seat_publicly` was rejected: it is the consent
for the **public** plan, and a profile that claims a choice the person never
made is no consent at all. Instead a second per-event switch:

- **Event's `seat_names_attendees`**, off by default, beside `seat_names_public`
  in the editor and on the same `EventSeatNamesPolicyChanged` (`seatNamesAttendees`,
  defaulting to false for older payloads), projected into
  `resource_event_windows.seat_names_attendees`.
- While it is on, a **signed-in attendee** — a viewer with a seat claim or seat
  ticket of the event, the reading `MySeatplanReader` already uses for "my
  seat" — sees the handle on every occupied place, whatever its occupant chose
  for the public plan. Point 2's occupant rule, point 3's "handle only" and
  point 7's erasure hold unchanged; a guest and any other account see nothing
  more than before, and the public occupancy still asks both consents.
- The handles ride on the viewer's own `private, no-store` answer
  (`MySeatplanData::$attendeeNames`), never on a public or cached-for-everybody
  response. They are built by `PublicSeatplanReader::attendeeNames()` and cached
  beside the occupancy in `seating:{event}` (point 4 now names two entries), so
  every bump of point 6 drops them too.
- Resources therefore keeps the handle of **every** account in
  `resource_seat_people` (`shows_seat_publicly` false for those who never opted
  in), filled for older accounts by `identity:replay-profiles`. A new handle of
  anybody bumps their events, not only of those who opted in.

An organiser who wants no names for guests turns `seat_names_public` off; the
two switches are independent.

## Alternatives rejected

- **Reusing `listed_in_attendees`.** One checkbox would mean two things: "list
  me as coming" and "find me at table C4". ADR-0064 refused the same merge for
  `profile_visibility`; a place discloses more than a roster does.
- **Reusing `profile_visibility = public`.** Different question, as ADR-0064
  said.
- **A `members` audience like the attendee list's** (names only for signed-in
  members). The answer is cached once for everybody; an audience that depends on
  the viewer needs a second cached string per audience and a viewer-dependent
  endpoint, and D-RES-07 made the block viewer-independent on purpose. The
  event's switch is a boolean: names are either on the public plan or not.
- **A switch per block or per plan.** The endpoints are addressed by event and
  plan and know no block, so a block's setting could only hide names the
  endpoint still serves. The event decides.
- **A longer-lived answer of their own for the names.** A seat that changes
  hands would show the old person's name at the new person's seat until it
  expired — a name on a place that is no longer theirs. Same entry, same TTL.
- **Reading the handle and the consent live from Identity at build time**
  (`UserDirectory`). It would still need an event to know *when* to bump the
  cache, and it puts a cross-module read on the hot rebuild; a projection that
  the same event keeps current does both (ADR-0065 §3).
- **Display names.** The display name is what is on an invoice; ADR-0064 and
  ADR-0065 both refuse to publish it.
- **Naming holds and orga reservations.** A hold may lapse in minutes; an
  organiser's own label is the organiser's and was never the person's consent.

## Consequences

- Identity: `users.show_seat_publicly` (default false), the profile settings
  checkbox (`ProfileDisclosureFields.vue`, extracted from `Profile.vue` with the
  attendee-list one), `ProfileUpdateData::$showSeatPublicly`, `UserProfileUpdated`
  widened, export and anonymization, `identity:replay-profiles`.
- Event: `events.seat_names_public` (default false), `EventData::$seatNamesPublic`,
  the editor checkbox, `Events\EventSeatNamesPolicyChanged` from `CreateEvent`,
  `UpdateEventDetails` and `EventStateAnnouncer`.
- Resources: `resource_event_windows.seat_names_public`, `resource_seat_people`,
  `Listeners\ProjectSeatPerson`, `Listeners\ForgetAnonymizedSeatPerson`,
  `Support\PublicSeatNames`, `Data\PublicSeatNameData`, the widened occupancy
  answer; the merge listener and the GDPR handler follow. The seat labels,
  tooltips and the list of the public block print the handle; `AccountMergeCoverageTest`
  allow-lists `resource_seat_people.user_id` (the account's own read model).
- A person has to be told to Resources before they can be named: until they
  save their profile with the box ticked (or `identity:replay-profiles` runs
  after they did), no row exists and nobody is named — the safe direction.
- The organiser's plan view is unchanged: the console keeps real names (ADR-0065
  §1) and has its own overlays (D-RES-05).
- Teams and tournament status stay out of the public plan: the handle is the one
  thing it says of a person.
