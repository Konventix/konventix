# Admission — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Admission owns **one person's right to be at an event**. Where Registration is
the commercial act, an Admission is the access right it produced: a named (or
still unnamed) holder, a role, a validity window, a badge, a scannable ticket
token, and a check-in history. One Registration grants N Admissions (ADR-0005),
and the two are deliberately separate objects — LanCore's `1 ticket = 1 gamer`
assumption is the mistake this module exists to avoid. Admission also owns the
**entrance API** and the offline-capable scanning client used at the venue
door.

The rule that shapes every decision here: **check-in asks "is this admission
valid?", never "is it paid?"** (ADR-0005). Payment state belongs to Commerce,
confirmation state belongs to Registration, and the door has no business
reading either.

## Owns

- **`Admission`** — a single person's access right: holder, buyer, admission
  role (`visitor`, `exhibitor_crew`, `speaker`, `press`, `crew`, …), validity
  window, and lifecycle state (issued, assigned, revoked, expired).
  `buyer_user_id` and `holder_user_id` are two independent nullable
  columns — the registrant who bought a registration-derived admission is
  not necessarily the person who ends up holding it (design §13). References
  its originating registration by ULID only.
- **Holder assignment** — an admission may be issued unassigned (group and B2B
  bookings) and be claimed or named later.
- **`AdmissionClaimLink`** — the mechanism by which a not-yet-named person
  attaches themselves to a holder-less placeholder (ADR-0032, which settles
  *where* the placeholder lives but leaves *how* it is claimed open). A
  temporary signed route whose signature expiry **is** the row's `expires_at`,
  so URL and record cannot disagree; a row rather than a bare signed admission
  id because a link needs revocation, an audit of who claimed which slot, and
  re-issuing without reviving a forwarded one. Re-issuing supersedes the
  previous live link, and a partial unique index keeps at most one live link
  per admission. Claiming burns the link **under a row lock**, closing the
  race ADR-0032 names as unbuilt: two people who both open the same forwarded
  link cannot both win. Optionally email-bound, so forwarding does not
  transfer the seat.
- **Ticket tokens** — the scannable credential, its format, and its issuance
  and rotation through `IssueAdmissionToken::current()`/`::rotate()`
  (ADR-0061). The token is stable across repeated issuance: `current()`
  returns the admission's existing nonce, only `rotate()` mints a new one,
  and a token carrying a superseded nonce is refused at the door
  (`token_nonce_hash`, `token_issued_at`,
  `CheckInRejectionReason::NonceSuperseded`).
- **The ticket document** — one A4 PDF page per admission
  (`Documents\TicketDocumentRenderer`, mirroring `BadgeDocumentRenderer`):
  an event band, a holder band with the QR, and a footer band naming the
  operator and where the full purchase conditions live. Rendered fresh on
  every request and stored nowhere, like the badge. Watermarked by
  Platform's shared `DocumentWatermark` service — a brand mark, a forensic
  repeat seeded from the admission id, and a TESTSYSTEM band off
  production — which Admission is the first module to call.
- **Badge** — the physical or printed identity of the holder at the venue:
  what is on it, when it is issued, and when it is reprinted.
- **The A6 badge** (#759, D-BDG-14, D-BDG-27) — an uploaded two-page PDF, the same
  for everybody and without personal data, kept in the brand's media library and
  referenced from a badge rule by its ULID. It replaces the retired per-event
  `BadgeTemplate` (D-ADM-05); the `badge_templates` table is left in place unread
  and goes in a later release. See "Badge rules" below.
- **`BadgeIssuance`** — when a badge was handed out, by whom, which `medium`
  (`label`, `a6`) and by which `route` (`entrance`, `console`, `batch`, `download`;
  D-BDG-25), so `reprint` is a fact read from the ledger rather than a caller's
  claim, and means an earlier entry of the same medium. `document_media_id` is the
  A6 PDF used. The rendered PDF
  is **not** stored: a badge is reproducible on demand from the admission plus
  its template, so unlike a GoBD-archived invoice (ADR-0031) keeping
  attendee-bearing documents on disk would add GDPR surface for no gain.
- **The ticket manager and the ticket page** (#292, #16) — the buyer of a
  registration is the **manager** of its admissions (`buyer_user_id`);
  whoever is named on one is its **holder** (`holder_user_id`). The
  manager names themselves (`Actions\AssignHolder`, never a third person
  without their consent), invites by address (`SendClaimLink`, the
  `admission.claim-link` mail) or by bearer link, withdraws
  (`RevokeClaimLink`) and takes a ticket back until the door has accepted
  it (`UnassignHolder`, `AdmissionHolderUnassigned`) — all from the
  `registration.mine.show` slot (`TicketManagerSlot`, built by
  `Support\BuildTicketManager`). An organizer does the same by capability
  (`Permission::AssignHolder`/`ReassignHolder`, the `operator` actor).
  Every ticket has a page, `/my/tickets/{admission}`, for holder and
  manager alike: the event band with the banner (the event's time as ISO
  instants plus the zone — `EventSummary::startsAtInstant()` — worded in the
  browser by `formatEventRange()`, ADR-0088; the PDF words the same time in
  the holder's language through `OperatorDateTimeFormat::wordedRange()`,
  D-PLT-22), the scan code as inline
  SVG of the *current* token (`Documents\TicketQr`, the same encoder the
  PDF uses), the seat, and Resources' seat button through the
  `admission.ticket.show` slot. Who downloads what (#316): the single
  ticket's PDF (`/my/admissions/{admission}/ticket`) is its holder's; the
  registration's combined file (`/my/registrations/{registration}/ticket`)
  is its buyer's, offered on the registration page only. The ticket page
  offers its own ticket and nothing more, and hands `registrationId` to
  the manager alone. The claim link's signed URL serves both the
  landing page (GET) and the claim (POST). The live hub carries no ticket
  card and no QR at all (operator decision 2026-09-24, confirmed twice,
  #341 — a scan code everybody standing around can see is unsafe): only
  the `admission.my-ticket-link` link (`Hub\MyTicketLink`, registered as a
  Platform `HubLink` at boot, D-HUB-05), pointing at this page. Removing
  the card also removed the hub's own `IssueAdmissionToken::current()`
  call — opening `/live` no longer mints an entrance token (#310's hub
  half; the ticket page above still does, on its own request).
- **`Models\AdmissionSeat`** (`admission_seats`) — which place an admission
  sits on, projected from Resources' `ResourceBookingConfirmed`/`Released`
  once they name an admission (#292 §5); the ticket page and the PDF name
  the seat from here. No personal data.
  **Rows (0.35.0, #615; D-RES-09, D-RES-14, ADR-0090):** the booking events
  carry trailing `seatRowId`/`seatRowLabel`; `admission_seats` and
  `admission_registration_seats` store them (`seat_row_id`, `seat_row_label`;
  `resources:replay-seats` backfills a place projected before). One wording
  (`Support\SeatWording`, resolved for a set of tickets by `Support\TicketSeats`
  and carried as `TicketSeatData::$wording`) names "Reihe 3, Platz 4" for a seat
  the holder picked in a row — or, for a ticket with no seat of its own whose
  registration's unbound places are **all in one named row**, "Reihe 3 – Platz
  noch nicht gewählt" instead of listing the row's places — on the ticket page,
  the PDF (words looked up inside each page's locale window), the manager's rows
  and the attendee list's Seat column (and its print and export); a
  registration whose unbound places are not one row keeps the list of places
  (#103). The console check-in desk's seat locator (Resources' slot) says the
  same. A row ticket's admissions are ordinary admissions: check-in is never
  blocked by a missing seat, and they are revoked only all together (D-REG-30).
- **`Models\Person`** — this module's own holder read model (display name
  and, since ADR-0065, the handle), projected from Identity's
  `UserRegistered`/`UserProfileUpdated` and
  backfilled by `identity:replay-profiles`, mirroring Registration's
  `Registrant` and Messaging's `Recipient`. Supplies the ticket's and the
  claim flow's holder fallback: the linked holder's handle on participant
  surfaces and in the `admission.claim-link` mail (ADR-0065, D-IDP-15), the
  display name on the documents this module renders, else "Unassigned" —
  the badge's own fallback, now shared rather than re-derived.
- **`Models\EventSummary`** (`admission_event_summaries`) — this module's
  own read model of an event's name, start, end, timezone, venue label and
  banner (`banner_media_id`, a Platform media ULID resolved through
  `MediaLibrary`, #292), projected from Event's `EventCreated`,
  `EventRescheduled`, `VenueAssigned`, `VenueUpdated` and
  `VenueUnassigned`, and patched (never replaced) on `EventDetailsUpdated`
  — the banner being the one column a details update may set to null,
  because both events always carry its current value. Supplies the
  ticket's event band;
  Admission may not read Event's models directly (ADR-0004), so this exists
  even though Registration keeps a similarly-shaped copy for its own mail
  path — two read models, not two owners. Since 0.35.1 it also holds
  `closed_at`, the instant Admission first heard the event close
  (`EventConcluded`, `EventArchived` or `EventCancelled`, the first one kept)
  — see **A closed event's tickets** below.
- **`Models\RegistrationSummary`** (`admission_registration_summaries`) —
  this module's own read model of a registration's type id, type name and
  status, one row per registration (attendee-list design §3, §4.4, #329).
  The attendee list labels each ticket with the type from here and the
  ticket detail shows the registration's status; neither reads
  Registration's tables (ADR-0004). Projected by
  `Listeners\ProjectRegistrationSummary` from `RegistrationConfirmed`
  (`confirmed`), `RegistrationCancelled` (flips an existing row to
  `cancelled`, never creates one: the event carries no brand) and the
  backfill `RegistrationStandingAnnounced` (`registration:announce-standing`).
  A null type id or name in a payload never overwrites a stored one.
  A row the backfill wrote for a `submitted` or `approved` registration goes
  stale when that registration is later approved or rejected, because the
  projection does not listen to those events; that is harmless, since such a
  registration has issued no admission and no ticket joins its row.
- **`admissions.buyer_user_id`** — the registrant who paid for or submitted
  the registration this admission came from, threaded from
  `RegistrationConfirmed`/`RegistrationAmended` and backfilled for
  pre-existing rows by Registration's `registration:announce-ownership`.
  Distinct from `holder_user_id`: a registration-derived admission is born
  with a buyer and no holder, and stays that way until someone claims it.
- **`admissions.entry_conditions`** — what the door will have to ask this
  holder for (ADR-0066 §6.4, D-ADM-06): the list `RegistrationConfirmed`
  carries beside its grants, stamped as **opaque scalars** on every admission
  the confirmation issues — `key`, `label`, `verification`, `document_hint`
  and nothing else. Admission reads no Registration table and learns of no
  assertion: it carries four fields to the entrance payload and the ticket
  and never looks them up again, so a condition reworded tomorrow does not
  rewrite a ticket already in somebody's pocket. Null on every admission
  issued before the feature — there is no backfill, and the door then asks
  for nothing. The `document_at_door` ones also get an `entry_conditions`
  entry in the delta feed (`EntranceDeltaEntry::KIND_ENTRY_CONDITIONS`,
  payload `{conditions: [{key, label, document_hint}]}`), which is how an
  offline device knows before the queue arrives. That stays PII-free: a
  label beside an opaque admission ULID says what was bought, never who
  bought it. The condition's **name and document hint print on the ticket**
  ("Student ticket — bring a valid student ID"); the **badge carries none of
  it** (D-ADM-07), and the registrant's own assertion sentence reaches
  neither.
- **Check-in and check-out records** — every scan, accepted or rejected, with
  checkpoint, device, operator, and timestamp. This is the audit trail of who
  was in the building. `scanned_at` and `synced_at` are separate: an offline
  device buffers, so a scan can reach the server long after the person walked
  in, and the trail must say when they actually did. Since #329 a row also
  carries `actor_user_id` (the admin who checked the ticket in or out from the
  console, null for a door scan; exported and nulled by the GDPR handler) and
  `conditions_checked` (the `[{key, outcome}]` door-check answers of an
  accepted check-in, ADR-0066 §6.4), which is where the ticket page and
  `Support\OwedDoorChecks` read what a ticket has already been asked. Those
  outcomes are the guest's data, so the holder's GDPR export lists every
  check-in on their own tickets with them; the rows stay on erasure as the
  attendance record (#329 final review M3).
  The door adds two more columns (#328 slice 3): `operator_user_id`, which
  crew member worked the device (the id alone, no name; kept only for a user
  who holds or held a crew admission for the event, `Support\OperatorAttribution`
  drops any other id and its label), and `operator_label`, free text of at
  most 60 code points for a door helper who is not on the crew list. The
  holder's GDPR export lists them as `operated_check_ins` (ids and facts, not
  the guest); erasure nulls both operator columns and leaves the row. An event-wide
  answer in `conditions_checked` carries `source: event` (a ticket-type answer
  is `type`, the default), because a type key and an event key live in
  different namespaces.
- **The console desk** (#329, attendee-list design §4) — the attendee list
  of an event (`/admin/events/{event}/attendees`), the ticket detail page
  (`/admin/tickets/{admission}`, `TicketDetailController`,
  `Queries\AttendeeTicketQuery`) and the console check-in and check-out
  (`POST /admin/tickets/{admission}/check-in|check-out`,
  `ConsoleCheckInController`, rate-limited by `admission-console-check-in`,
  60 a minute per account). Every write goes through
  `Actions\CheckInFromConsole` and the shared core `RecordCheckIn`, so the
  console cannot admit anyone the door would refuse; the operator only
  answers the door checks. The ticket is read through
  `Queries\AttendeeTicketQuery` (`CheckInAttendees`) and narrowed to the
  console brands (404 otherwise).
- **`Checkpoint`** — a named door at an event. **Carries no policy**: whether a
  repeat scan is a conflict or legitimate re-entry is the event's decision
  (D-ADM-03), and a checkpoint only enforces it. The absence of a policy
  column is that decision made structural (ADR-0033). `kind` (`door` or
  `console`, `CheckpointKind`) is not a policy either: each event has one
  `console` checkpoint, created on the first console check-in, that the
  console writes against and no device is ever enrolled at; anything offering
  checkpoints to a device reads `Checkpoint::doors()` (#328).
  `hands_over_pickups` (ADR-0087 points 6 and 10, #607) makes a door a
  **pickup point**: every device enrolled there may look up pre-ordered goods
  by their pickup code and hand them over. Not a policy for the people
  scanned there but what the devices are trusted with; switched in the
  Checkpoints tab (`SaveCheckpoint`, `manage-checkpoints`; a rename that does
  not send it keeps it), off for every existing door, never true for the
  console checkpoint (`Checkpoint::handsOverPickups()`).
  `station_id` (D-ADM-09, 0.35.0, #620, design
  `docs/superpowers/specs/2026-10-22-checkpoint-stations-design.md`) names
  **the station of the event's plan a door stands at** — guidance for people,
  not trust for devices: it never sets `hands_over_pickups` (ADR-0087 point
  10; interpretation I-CK1). A plain ULID with no foreign key into
  `Models\EventStation`; only a door has one, several doors may share a
  station, a door has at most one. `SaveCheckpoint` takes it as the door's
  whole form (**null clears it**) and accepts a station only when it is
  *chosen*: found by its id alone, then the door's own brand and event, and
  published, active and not removed — an unchanged binding to a station that
  has since left the plan is kept through a rename. A station that is
  withdrawn, switched off or removed keeps the binding: the Checkpoints tab
  says "no longer on the plan" (no link) and the device shows nothing, until
  the organiser rebinds or the station comes back. A renamed station renames
  everywhere at once (the read model is read live).
- **`Models\EventStation`** (`admission_event_stations`) — Admission's own
  read model of the stations drawn on the events' hall plans (ADR-0086 point
  4, D-ADM-09), projected by `Listeners\ProjectEventStation` from Resources'
  `StationChanged` and never from Resources' tables. **The row's `id` is the
  station's id** — the one and only key, so the lookup and the upsert go by it
  alone (never also by brand or event: the #589/#605 lesson), a redelivery, a
  `resources:replay-stations` run or a station announced under another brand
  or event changes or finds the one row, and a rival insert is met by the key
  violation in a savepoint and updates the row it left. Carries `brand_id`
  (from the payload, never ambient context), `event_id`, `plan_id`, `name`,
  `type` (the `StationType` wire value as sent), `active`, `published`,
  `removed`; a removed station keeps its row. "On the plan" is `published &&
  active && ! removed` (`scopeOffered()`, `isOnPlan()`). Ungated like every
  projection. No personal data. Read by `Lookups\EntranceLookups::stations()`
  (the tab, ordered check-in, pickup, the rest, each by name) and by
  `Doors\EntranceDeltaPayload` (the device's station).
- **`EntranceDevice`** — one enrolled scanner, holding a hash of its own bearer
  token and revocable individually. Replaces LanCore's single shared
  integration token, where one leak meant re-tokening every scanner at the
  venue. Devices hold **no attendee data at all**.
- **Undo of a check-in** (entrance PWA design §5.4, D-ENT-06). A door check-in
  can be taken back by the device that made it, within five minutes (both
  device timestamps, so a late sync still counts). `Actions\CancelCheckIn`
  marks the row (`cancelled_at`, the cancelling device and operator) and never
  deletes it; every reader of "in" goes through `CheckIn::standing()`
  (accepted and not cancelled), so the log keeps the history and presence,
  owed checks and the re-entry rule see the scan as gone. The delta gets a
  `check_in_cancelled` entry only when no standing `in` row is left for the
  admission. `AdmissionCheckInCancelled` (with `remainsCheckedIn`) is the
  cross-module unwinding: Admission recomputes presence, Commerce lifts the
  refund block and Competition the door presence, unless another check-in
  remains. A check-out is never undone; the console corrects with a check-in.
- **`EntranceSigningKey`** — Ed25519 keypairs signing KVX1 tokens. Retirement
  and expiry are distinct: a retired key stops *signing* at once but keeps
  *verifying* until every token it signed has expired, so rotation never
  invalidates a QR already in an attendee's wallet.
- **The entrance delta feed** — the PII-free list of revoked and
  already-checked-in admission IDs that supplies the negative decisions a
  signature cannot make (ADR-0033 Option C). Carries **opaque IDs only** — no
  names, no hashes standing in for names. Cursor is a monotonic sequence, not
  a timestamp, because venue hardware has unreliable clocks.
- **`EntranceEventProfile`** — this module's *read model* of the two Event
  facts a door needs with no network: the event-day calendar and the re-entry
  policy. Projected from `EventDaysChanged` and `EventReentryPolicyChanged`
  (ADR-0004 forbids reading Event's models). The calendar's dates are the
  event's local dates (ADR-0027), so `dayCovering()` reads a moment's date in
  the event's zone, taken from `EventSummary` (UTC until one is projected):
  00:30 in Berlin in summer belongs to the new local day although it is
  22:30 UTC the evening before. The door device and `PresenceWindow` read the
  same local date, so the core, the console, the attendee list, the device
  and the hub agree on the day (#329 final review I1).
- **`EventPresence`** (`admission_event_presence`) — one person's standing at
  one event (D-HUB-01/02): when they were first admitted, where they last
  scanned (`last_direction`), and whether the live hub is open to them
  (`hub_access`, derived but stored so no consumer does date math;
  `window_ends_at` null means "until the event concludes"). Written only by
  `Projections\ProjectEventPresence` off an accepted scan; closed by the event
  ending, the admission being revoked, or the once-per-day window passing
  (`admission:close-presence-windows`, every minute). Nobody outside
  Admission reads the table — Platform and Community learn of it through
  `ParticipantAdmitted` and its siblings. Exported and deleted (both modes)
  by the GDPR handler: a presence without a person means nothing. Counted
  on `admission_hub_access_total{brand, outcome}`.
  `announced_hub_access` and `announced_direction` are not state but the
  acknowledgement of it — the values the participant events have actually
  carried out of the module. The projection runs from a queued job and the
  handlers behind those events are not queued, so one of them throwing fails
  the job after the row was saved; deciding "did this transition?" from the
  saved row would let the retry swallow the event for good. The markers move
  only after the dispatch, so a retry re-emits exactly once. Null means
  nothing has been announced yet and is never defaulted to a value on
  insert — a row that reached `hub_access = false` with the marker still
  null is one two dispatches died on, and the sweeps keep picking it up
  until it is settled.
  `admission:replay-presence` re-emits `ParticipantAdmitted` and
  `ParticipantPresenceChanged` for every row that still has access (`--event`
  scopes it), and `--event=… --seed` rebuilds an event's rows from its
  accepted check-ins — the rollout step for a release that lands mid-event,
  when everybody already inside would otherwise have no hub
  (`docs/operations.md`).
- **Validity evaluation** — the single authority that decides whether a
  presented token grants entry right now.
- **Revocation and blocking** — including house bans and lost-badge
  invalidation.
- **The entrance API** — the endpoints the door client uses to download the
  validity manifest, submit scans, and reconcile after reconnecting.
  Since #328 slice 3 the delta also carries `door_checks` (the event-wide
  check list) and `crew` (the name-tag roster: user id and display name of the
  non-revoked crew holders). The crew list is the one place a device receives
  personal data, and only a device of the same event and brand gets it
  (ADR-0033 amendment). A scan may carry `operator_user_id` or
  `operator_label`; the server resolves them through `OperatorAttribution`.
  The delta's `checkpoint.hands_over_pickups` tells a device it sits at a
  pickup point. Its `checkpoint.station` (D-ADM-09, #620) tells it where on
  the event's plan it stands: `{name, type}` of the station while that is on
  the plan, else `null` (no station, withdrawn, switched off, removed, or an
  id Admission never heard of) — read by the id from `admission_event_stations`
  and held to the device's brand and the checkpoint's event; no ids, nothing
  personal. The entrance app words it in its header ("Station: Einlass Nord
  (Check-in)"), refreshed with every delta, and shows nothing for `null` or a
  server older than 0.35.0. No plan picture on the device.
- **The pickup mode of the entrance API** (ADR-0087 points 6 and 10, #607,
  0.34.1). `POST /api/entrance/pickups/lookup` and `/pickups/hand-over`
  (`EntrancePickupController`, throttle `admission-entrance-pickup`, 60 a
  minute per device for both, `no-store`) let a device at a pickup point
  hand over pre-ordered goods **online only** — Admission never reads an
  order: `LookUpPickupFromDevice` and `HandOverPickupFromDevice` ask
  Platform's `Fulfillment\PickupHandover` (Commerce binds it) at the device's
  brand and the event of its checkpoint. Both are POSTs so the code never
  sits in a URL. The device's right is asked first (`HandsOverAtPickupPoint`:
  the entrance-device actor and a checkpoint that is a pickup point, else a
  403 and an audited denial), then whether anything answers the contract (503
  when not), then the body. The lookup finds a paid pickup order by its whole
  code (typed or `KVXP1.<code>`) and answers the lines with what is left, the
  age marks, the buyer's name and the ticket hint (D-COM-23: a hint, whoever
  shows the code collects); an unknown code, one of another event or brand
  and an unpaid order are one 404. Since that names a person on a door
  screen, **every lookup is audited** (`EntrancePickupLookedUp`,
  `admission.entrance-pickup-lookup`: device, checkpoint, event, name tag,
  found — never the code). The handover sends per line the units going out
  and the line's handed-over count as the device saw it, plus the age
  confirmation for 16/18 goods (D-COM-33); a refusal is a 200 with the
  refusal code and the order as it now stands — a resend after a lost answer,
  or a second tablet, is `changed` and hands nothing out twice. The name tag
  goes through `OperatorAttribution` as on a scan and reaches Commerce's audit
  rows in the `HandoverActor` with the device. The app dispatches on the
  `KVXP1.` prefix before it evaluates anything, so a pickup QR is never
  buffered or written to the history; the order lives in `PickupSheet`'s refs
  only (`pickupSheet.guard.test.ts`), and a device that is not at a pickup
  point shows a red "pickup code" screen.
- **Event-wide door checks** (#328 slice 3, D-ENT-05) — checks an operator
  declares for a whole event, edited on the Einlass page and saved as one list
  by `Actions\SaveEventDoorChecks` (stable ULID keys, so a rename keeps
  earlier answers attributable). Scope `first_entry` (asked until the
  admission has a standing entry) or `every_entry`. `Support\OwedEventChecks`
  works out what is owed, `Support\OwedChecks` merges it with the ticket's
  ADR-0066 checks, each tagged with its `source`. The door asks them on its
  own; the console Check-in tab is the fallback for a desk without the tablet:
  a scan field for a USB scanner or the camera, `Doors\ResolveScannedAdmission`
  to turn the code into an admission, then the same dialog and
  `CheckInFromConsole` as the attendee list (`Support\BuildAttendeePage`).
- **The Check-in tab's UI slot `admission.entrance.check-in`** (F3c,
  D-RES-04) — other modules put a panel next to the guest the desk has
  selected. The controller resolves it with the event's brand in context
  (`Platform\Slots\ConsoleSlots`, `eventId` and `brandId`), the page renders
  what it is handed and binds the selection to each panel as `subject-ids` (the
  ticket a scan resolved to, the one a row's check-in or check-out opened, or the
  row's "Show seat on the plan" — the selection outlives the dialog, the guest is
  still being told where to go) and `subject-names` (the holder's name, else
  "Unassigned"). Resources fills it with the guest's seat on the plan; Admission
  reads nothing of it, offers the row action only through `attendeeColumns`'
  optional `onShowSeat` (the attendee list passes none) and renders nothing for
  a slot nobody fills. Admission's own `admission_seats` stays what it was: the
  place's label for the list and the ticket, not its id (the plan is Resources').
- **The offline-capable entrance client.** Runtime separation in Konventix is
  reserved for genuine offline requirements, and this is the one named case
  (ADR-0002, `docs/architecture/overview.md`): the door must keep working when
  the venue's uplink does not. Admission owns both sides of that sync contract.
- **Who holds a ticket for an event, for Messaging** — answers Messaging's
  `Contracts\AdmittedAudience` (`Audience\AdmissionHolderAudience`, #102):
  every account holding an assigned admission (`holder_user_id`) for the
  event on that brand, each once — crew included, revoked and expired not,
  check-in irrelevant. Messaging narrows the ids to the brand's active
  members through Identity; no model crosses.
- **Attendance, for coupon audiences** (#440) — binds Platform's
  `Audience\EventAttendance` (`Audience\AdmissionEventAttendance`) from standing
  check-in records (the person is `check_ins.holder_user_id`, stamped at the scan, so a
  later transfer does not move attendance), and its `AdmissionEventAudience` contributes holders to
  `EventAudience::userIdsFor()`.
- **Who holds a valid ticket, for Competition and Commerce** (D-PLT-23,
  D-CMP-40, ADR-0085) — answers Platform's `Audience\TicketHolding` through
  the tagged `Audience\AdmissionTicketHolding`: an admission of the event
  held by the person (`holder_user_id`), `issued` or `assigned`, crew
  included, revoked, expired and merely bought not. Of several it names one
  already locked, then a registration's before a crew ticket, then the
  oldest — the admission the asker then locks.
- **Ticket locks** (`Models\AdmissionLock`, `admission_locks`, D-ADM-08,
  ADR-0085) — another module's record (a competition entry, a pickup order)
  rests on this admission staying with its holder. A row per admission,
  origin module and reference, with the origin's `reason` key and its
  `label` ("die Anmeldung zu „CS2 5on5“"), stored as given and never
  interpreted. Written by `Actions\LockAdmission` off Platform's
  `AdmissionLockRequested` — only for the named person's valid ticket of
  that brand and event, under the admission's row lock; anything else is
  answered `AdmissionUnlocked` (`refused`) — and deleted by
  `Actions\ReleaseAdmissionLocks` off `AdmissionLockReleased` (one
  admission, or every one of a reference). While a row exists `AssignHolder`,
  `UnassignHolder`, `ClaimAdmission` and `IssueAdmissionClaimLink` refuse
  with `AdmissionLockedException`, naming every label, oldest first
  (`Support\AdmissionLocks`, asked after the row lock); the ticket manager
  shows a *Locked* badge with the labels and disables its holder actions,
  the console ticket page shows the same. Cancellation, quantity reduction,
  refund and crew release are never refused: each revokes, and
  `Listeners\ReleaseLocksOnAdmissionRevoked` removes the revoked
  admission's locks in the same commit (`ReleaseLocksOfRevokedAdmission`),
  announcing `AdmissionUnlocked` (`revoked`). A checked-in admission a
  cancellation keeps keeps its locks. Counted on
  `admission_ticket_locks_total{brand, outcome}`. No personal data beyond
  the ids; a row goes with its admission (FK cascade). Every path takes
  its locks in one order (#596, ADR-0085 point 8): the reference's advisory
  lock (lock and release only), then the admission rows in ULID order, then
  the lock rows — so a release that arrives while its lock is still
  committing waits and removes it. Keys that do not fit (an origin or
  reason empty or over 64 characters, a reference that is no ULID) are
  refused, never thrown or truncated (point 9). A lock whose origin forgot
  it is released by hand with `admission:release-locks {admission}`
  (`--origin`, `--reference`, `--dry-run`), which announces `released`
  (point 10, `docs/operations.md`).
- **A closed event's tickets** (`Support\EventClosing`, D-ADM-10,
  ADR-0092) — once the event is concluded, archived or cancelled, the buyer
  and a claimant can no longer change who holds a ticket. The trigger is the
  lifecycle state, not the end date and not the import marker: an imported
  past event arrives `concluded` and is locked at once, an imported upcoming
  one stays open until it concludes, and a past event that is still
  `published` is locked by concluding it in the console. The fact is
  `admission_event_summaries.closed_at`, stamped by `ProjectEventSummary`
  (`handleConcluded`, `handleArchived`, `handleCancelled`) with the closing
  event's own instant; the first stamp is kept, a later closing or a replay
  moves nothing, and the row is created when the event was never heard.
  `AssignHolder` and `UnassignHolder` refuse `ACTOR_MANAGER`,
  `IssueAdmissionClaimLink` and `ClaimAdmission` refuse everyone, all with
  `EventClosedException` ("This event is over, so its tickets can no longer
  change hands."), asked inside the transaction right after the admission row
  is locked and before the ADR-0085 guard. **Organisers may correct**: the
  desk (`ACTOR_OPERATOR`, with `admission.assign-holder` or
  `admission.reassign-holder`) still names and takes back, and nothing that
  ends or moves a ticket on its own (cancellation, refund, crew release,
  account merge, a seat release) goes through this guard. The ticket
  manager's controllers answer the exception with the form error; a claim
  link opened after closing — the landing page and the redemption — is the
  same 410 as an expired one. Withdrawing a standing invitation stays
  allowed (harmless). `TicketManagerData.eventClosed` tells the rows: no
  *This one is mine*, *Invite*, *Take back* or link to copy, an *Event is
  over* badge and the sentence in their place; the seat is shown, and the
  seat picker is Resources' (D-RES-15). **Rollout:** rows that predate the
  column have no `closed_at`, so run `event:replay-details --with-state` once
  after the migration (it fires the current lifecycle event of each event and
  only that one, so an archived event closes through `EventArchived` alone);
  until then those events stay open. A repeat is harmless.

### Badge labels and label stations (#655, 0.38.0)

D-BDG-01..10: the badge is a pre-printed A6 (made outside Konventix) plus a
**label printed on demand** at the entrance and stuck on. Konventix is the data
source; a Raspberry Pi with a Dymo LabelWriter 550 (101 x 54 mm, Dymo 99014)
pulls print jobs. Konventix never connects to the Pi.

- **Settings.** `admission_badge_settings` (`Models\BadgeSetting`), one row per
  admission with the holder who chose and five switches: username, name, seat,
  ticket type, social handles. The profile QR (`/u/{username}` on the brand's
  host, no Einlass token, D-BDG-03) shows whenever a username exists, with no
  switch. Defaults while the visitor never chose: username, seat, ticket type
  on; name and handles off. A row whose `holder_user_id` is no longer the
  admission's holder is ignored: **the settings reset when the holder
  changes**, without a listener. A crew admission (role, no registration,
  D-STF-01) always shows its role as the ticket type (D-BDG-09). Only the
  holder edits (`Actions\SaveBadgeSettings`, `PUT /my/tickets/{admission}/badge`),
  never the buyer who merely manages the ticket. GDPR: exported as
  `badge_settings`, deleted with the account; the `Person` copy (name, username,
  email, social handles) is scrubbed to the tombstone by `AdmissionGdprHandler`
  (`Person::isErased()`: the resolver then prints no name, handle or QR, and
  `ProjectPerson` leaves the row alone). On an account merge the settings move
  only with the tickets that moved.
- **Rendering.** `Labels\BadgeLabelRenderer` draws a 1-bit PNG with GD and the
  bundled DejaVu Sans (`resources/fonts`): 1109 x 608 px (300 dpi, the LabelWriter
  550's imageable area on the 99014 label), or 608 x 1109 for `rotate=90`
  (clockwise). No grey, no anti-aliasing; the QR is drawn
  module by module at an integer scale; long names shrink, then get an
  ellipsis. `Labels\BadgeFieldsResolver` builds the fields from Admission's own
  read models: `Person` (now also `social_links`, projected from
  `UserProfileUpdated`, backfilled by `identity:replay-profiles`),
  `RegistrationSummary.type_name`, the ticket's seat wording. The QR URL is
  built from the brand's host (`BrandUrl`) because Admission may not import
  Community (ADR-0004). **The QR follows the Username switch**: Username off
  means no QR and no `qr_url` (the operator may change this later). The preview `GET /my/tickets/{admission}/badge-label.png`
  (holder only; unsaved switches in the query string; `throttle:60,1`) is the same
  renderer, so the preview IS the print. The image is never stored.
- **Stations.** `admission_label_stations` (`Models\LabelStation`): brand, event,
  nullable checkpoint (null = event-wide), nullable `lane_id` (a station on a
  lane always carries the lane's checkpoint; D-BDG-13), label, `kls_` token (SHA-256 hash,
  shown once), `rotate` (0|90, default 90), `last_seen_at`, `revoked_at`,
  `expires_at`. A device class of its own: entrance devices stay PII-free
  (ADR-0033). Console: Einlass -> Label stations (`manage-checkpoints`):
  enrol, revoke, liveness, open and failed jobs, **Print test label**.
- **Lanes** (D-BDG-13, `admission_checkpoint_lanes`, `Models\CheckpointLane`:
  brand, `checkpoint_id` (cascade), name unique per checkpoint, `sort_order`).
  A scanner (`entrance_devices.lane_id`) and a label station
  (`admission_label_stations.lane_id`) may each stand on one lane of their
  checkpoint; a printer may instead serve all lanes of a checkpoint
  (`lane_id` null) or the whole event (`checkpoint_id` null). Everything is
  optional; with no lane assigned the routing is the checkpoint's. Deleting a
  lane sets `lane_id` to null on its devices and stations (they fall back to
  the checkpoint); deleting a checkpoint takes its lanes with it, and is refused while it has a
  non-revoked label station (`checkpoint_id` is `nullOnDelete`; the station would
  turn event-wide). Actions
  (`manage-checkpoints`): `SaveCheckpointLane`, `DeleteCheckpointLane`,
  `AssignDeviceLane` (the lane must belong to the device's checkpoint),
  `PlaceLabelStation` and `CreateLabelStation` (a lane implies its checkpoint,
  a contradicting checkpoint is refused); another event's lane reads as unknown.
  Console: Einlass -> Checkpoints (lanes per door), Devices (lane column and
  select), Label stations (one "Assigned to" select: whole event, checkpoint
  (all lanes), checkpoint -> lane; changeable on the row).
  **Routing** (`QueueFirstLabel::stationFor`): the lane is the first check-in's
  device's `lane_id` (a console check-in has none and follows its own rule, below). *Active* = not revoked, not
  expired; *online* = `last_seen_at` within `LabelStation::ONLINE_WITHIN_SECONDS`
  (60); *least busy* = fewest jobs pending or fetched, ties to the oldest
  enrolled. To pick from a set: all `print_on_check_in` off -> no label;
  otherwise the least busy online enabled station; with none online, the least
  busy enabled one holds the label until it returns. In order: (1) the
  scanner's lane has active stations: pick from them; if none is online, an
  online enabled all-lanes station of the checkpoint, else hold at the lane's
  least busy enabled one - never another lane's printer; (2) else the
  checkpoint's all-lanes stations; (3) else its lane stations (unassigned
  scanner, a lane without printer); (4) else the
  event-wide stations (the checkpoint has no active station at all, or the
  check-in has no checkpoint); (5) else none. A set is never failed over to the
  next: an event-wide printer may stand at the info point, and a label there is
  worse than an open job at the door. **A console check-in** (the event's console
  checkpoint) uses none of (1)-(4): the event-wide stations with
  `print_on_check_in` on first; with none, any enabled active station of the
  event by the usual pick (least busy online, else hold); a station with the
  switch off is never chosen. Out of scope: the Entrance PWA and its
  delta feed (devices stay PII-free), the `/api/label-station` contract, per-lane
  check-in statistics.
- **Jobs.** `admission_label_jobs` (`Models\LabelJob`), kinds `first`, `reprint`,
  `test` (sample fields, no admission). Lifecycle: `pending` -> `fetched` ->
  `printed` | `failed`; `pending`/`fetched` older than 30 minutes -> `expired`
  (also checked on read); a fetched job unacknowledged for 60 s is delivered
  again; jobs are pruned after 30 days (`admission:expire-label-jobs`, every
  minute). `Listeners\QueueLabelOnFirstCheckIn` (queued, after commit) runs
  `Actions\QueueFirstLabel` on `AdmissionCheckedIn` direction `in`: only the
  first standing check-in of an admission - the one with the least
  `(scanned_at, id)`, decided under a lock on the admission row - and only
  without a live (pending, fetched, printed) `first` job; a partial unique index
  (`admission_label_jobs_one_live_first`) enforces it and a violation reads as
  "already queued". A cancelled check-in queues nothing, and
  `Listeners\ExpireFirstLabelOnCheckInCancelled` expires the admission's pending
  `first` job when no other standing check-in remains (a fetched or printed one
  stays); expired and failed jobs do not block the next first check-in; routed as described under **Lanes** below, else none (logged). A station can
  switch this off (`print_on_check_in`, D-BDG-12, Einlass → Label stations): a
  set of stations that are all off prints nothing (an explicit off decides, it
  does not fall through), and an off station is never picked from a set that has
  an enabled one. Test labels and reprints still work. Reprint:
  `Actions\RequestLabelReprint` from the ticket page (`print-badge`; refused
  unless the ticket is issued or assigned; audited as
  `admission.label-station.reprint-requested`, a test label as `test-requested`).
  Fail and ack take the same row lock; a fail never overwrites `printed`, and a
  job counts once in `admission_label_jobs_total` (an ack after a fail is not
  counted again). An ack
  writes the `BadgeIssuance` (`Support\RecordBadgeIssuance`, shared with the PDF
  badge), so the reprint flag stays derived from the ledger.
- **API** (`/api/label-station/...`, `EnsureLabelStation`, bearer token, 401 for
  unknown/revoked/expired, `last_seen_at` on every call, runs as the system
  actor `admission:label-station`): `GET ping`; `GET jobs?wait=0..25` (up to 10
  pending jobs oldest first, marked fetched; the server answers at once);
  `GET jobs/{id}/label.png?rotate=0|90` (404 for another station's job, 410
  expired); `POST jobs/{id}/ack` (204, idempotent); `POST jobs/{id}/fail`
  (`reason` max 200, 204). `fields` carries only what the holder enabled. The
  client on the Raspberry Pi lives in its own repo, `konventix/label-station`.
- **API version and status report** (0.38.1, label-station#3 and #4). The
  `station` object of `ping` and `jobs` carries `api_version` (integer, 1;
  `LabelStationPayload::API_VERSION`). Fields are only ever added within a
  version; a change that breaks a client raises it. A client treats a missing
  value (0.38.0) as 1 and a higher major version as a warning, not a stop.
  `POST /api/label-station/status` (same auth, 204, `Actions\RecordLabelStationStatus`)
  takes `client_version` (required, max 40), `printer_state`
  (`idle|printing|stopped|unknown`, `Enums\PrinterState`), `labels_remaining`
  (nullable integer >= 0; the CUPS client sends null) and `detail` (nullable,
  max 200, no personal data). Only the latest report is kept, as nullable
  columns on `admission_label_stations` (`client_version`, `printer_state`,
  `labels_remaining`, `status_detail`, `status_reported_at`); no history.
  A client reports every 30 s and when the state changes; a server without the
  endpoint answers 404 and the client backs off. Console (Label stations tab):
  a **Printer** column with state, client version and report time, unknown for
  a station that never reported, and a red warning when the station has open
  jobs while its printer is `stopped` or it was not seen for 3 minutes
  (`LabelStation::stallReasonAt()`, `STALE_AFTER_SECONDS`).
- **Audit, reprint and metrics** (0.38.1). Enrolling, revoking, moving (placing)
  a station and switching print-on-check-in write audit entries
  `admission.label-station.{enrolled,revoked,placed,print-on-check-in-changed,reprint-requested,test-requested}`
  with the acting user (events in `Events\LabelStation*`; the token is never part
  of them; a repeated revoke or an unchanged placement or switch writes none).
  Lanes, checkpoints and devices' lane assignment are not audited, as for
  devices and checkpoints. The attendee list has a row action **Reprint label**
  (for issued and assigned tickets, `print-badge`, when the event has a usable
  station) reusing `RequestLabelReprint` and `ReprintStationsQuery`, and
  returning to the list. Metrics: counter `admission_label_jobs_total{brand,outcome=printed|failed}`
  (once per job), snapshot gauges `admission_label_jobs_open{brand}` and
  `admission_label_stations_stalled{brand,reason=printer_stopped|not_seen}`
  (`Metrics\AdmissionGauges`), on the sale dashboard's "Label stations" row;
  alert `KonventixLabelStationStalled` (warning, 5 minutes).

## Does not own

| Nearby concept | Owned by |
|---|---|
| The contractual act, the `RegistrationType`, its axes and quotas | **Registration** — Admission reacts to `RegistrationConfirmed`; it never creates or judges a registration |
| Whether anything was paid, orders, invoices, refunds | **Commerce** — the door never consults payment state (ADR-0005) |
| Whether a registration is confirmed | **Registration** — confirmation is an input that produced the admission, not a condition re-checked at the gate |
| The seat, booth, room, or device the holder may use, and its booking | **Resources** — an admission may reference a booking by ULID for display, but does not own it |
| The user account, real identity, and profile of the holder | **Identity** — Admission keeps a holder read model for badge names and lookups (ADR-0004) |
| Platform authorization roles and permission grants | **Platform** plus per-brand role data (ADR-0013). An admission role is an access label at the venue, not a Gate role |
| Shift plans and duty rosters for crew | **Staffing** — a crew admission says someone may enter, not what they are rostered for |
| Event dates, venue definition, and the programme | **Event** and **Agenda** — Admission reads validity boundaries from Event |
| Sending the ticket to the holder | **Messaging** |
| GDPR export and deletion orchestration | **Compliance** — Admission contributes its own `src/Gdpr/` handler, which matters because check-in logs are attendance data |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

All rows below are **proposed**: no code exists yet, and names are expected to
firm up while the first flow is built.

| Event | Emitted when | Payload |
|---|---|---|
| `AdmissionIssued` | An admission is created from a confirmed registration's grants, or for crew | `admission_id`, `registration_id` (nullable), `event_id`, `brand_id`, `role`, `holder_user_id` (nullable), `issued_at`, `buyer_user_id` (nullable, #292 — so Resources' admission read model knows who may seat the ticket) | implemented |
| `AdmissionHolderUnassigned` | An admission loses its holder without losing its existence (#292, #73): the buyer took it back or an organizer cleared it at the desk. Refused after check-in. The seat stays with the admission | `admission_id`, `registration_id` (nullable), `event_id`, `brand_id`, `previous_holder_user_id`, `unassigned_by_user_id` (nullable), `reason_code`, `unassigned_at` | implemented |
| `ClaimLinkIssued`, `ClaimLinkSent`, `ClaimLinkRevoked` | A claim link is minted (bound to an address or a bearer link), its invitation mail handed to Messaging or refused (`sent`), or withdrawn by its issuer (#292 §9). Exist for the metrics recorder; carry `link_id`, `admission_id`, `brand_id` and the one flag each | implemented |
| `AdmissionOwnershipAnnounced` | Backfill only (#292): the admission's current holder, buyer and state, re-emitted by `admission:announce-ownership` so Resources' `resource_admissions` can catch up on rows older than that read model. **Only a projection may listen** — a test scans every provider for it | `admission_id`, `registration_id` (nullable), `event_id`, `brand_id`, `holder_user_id` (nullable), `buyer_user_id` (nullable), `state` | implemented |
| `AdmissionHolderAssigned` | An initially unassigned admission gets a named holder. `viaClaimLink` separates self-service claiming from an organizer naming someone at a desk — both end in the same state, only one means a person proved possession of a link | `admission_id`, `registration_id`, `event_id`, `brand_id`, `holder_user_id`, `via_claim_link`, `assigned_at` | implemented |
| `AdmissionLocked` | Another module's ticket lock was written (ADR-0085), once per lock and after commit — a repeated request is the same lock and emits nothing. For read models and the metrics recorder | `lock_id`, `admission_id`, `event_id`, `brand_id`, `holder_user_id`, `origin_module`, `reason`, `reference_id`, `locked_at` | implemented |
| `AdmissionUnlocked` | A ticket lock no longer holds (ADR-0085), one per lock, after commit. `reason` is `AdmissionUnlockReason`: `released` (the origin asked), `revoked` (the admission was revoked; `revocation_reason_code` is `AdmissionRevoked`'s), `refused` (a request named an admission that was not the person's valid ticket of that brand and event; `lock_id` null, nothing was written). On `revoked`/`refused` the origin asks `TicketHolding` again before treating its record as having lost its ticket | `lock_id` (nullable), `admission_id`, `event_id`, `brand_id`, `holder_user_id` (nullable), `origin_module`, `lock_reason`, `reference_id`, `reason`, `revocation_reason_code` (nullable), `unlocked_at` | implemented |
| `AdmissionReassigned` (proposed) | An admission is transferred to a different person | `admission_id`, `previous_holder_user_id`, `holder_user_id`, `reassigned_at` |
| `AdmissionRevoked` | An admission stops being valid before its window ends — emitted by `Actions\RevokeAdmissionsForRegistration` when the registration behind it is cancelled (ADR-0057 point 6) | `admission_id`, `registration_id` (nullable — a crew admission has none, D-STF-01), `event_id`, `brand_id`, `revoked_by_user_id` (nullable — the sweep-driven cancellation has none), `reason_code`, `revoked_at` |

Crew ticket (#661, replaces the window of #134; D-CRW-01): a crew admission is the admission with **no registration**, one per person and event, valid for the whole event: no window, no shift, role `crew`. `Staffing\Events\CrewMemberAdded` issues it (`Actions\IssueCrewAdmission`, idempotent per person and event, `admission:crew-issue`), `CrewMemberRemoved` revokes every live crew ticket of the person and event, also after a check-in (`Actions\RevokeCrewAdmission`, reason `crew_removed`, `admission:crew-revoke`). `Actions\CollapseCrewAdmissions` brings several live crew tickets of one person (older data: one per shift; an account merge) down to one: it keeps one with a ticket lock, else one with a check-in, else the earliest minted QR code, else one with a first label, else the oldest; revokes the rest like any ticket (reason `crew_duplicate`, a `revoked` delta entry each, the survivor untouched at the door); moves a printed first label and the label switches of a duplicate to the survivor so it prints no second badge; and clears any window the survivor still carries. `admission:normalize-crew-tickets` (`--dry-run`, idempotent, sends nothing) runs it for existing data. The columns `assignment_id` and `shift_id` stay for old rows and history; nothing reads them. Every place that tells crew from guests uses `Admission::crew()` / `guests()` (registration absent / present): the name-tag list (`EventCrew`), the statistics, `OperatorAttribution`, ticket holding, the account merge. The door lets a crew ticket in outside the event days and **exempts it from the event's re-entry rule** (`RecordCheckIn`, which the console's check-in goes through too, and the offline door, which learns the crew tickets from `crew_admissions` in the delta; a door that has not synced applies the rule as before): a crew member may step out and come back under `once_only` and `once_per_day`, every check-in is still recorded, guests keep the rule, and a revoked ticket is refused as ever. `CrewMemberAdded` and `CrewMemberRemoved` are handled after their commit and can arrive out of order, so the listeners act on Platform's `Audience\CrewRoster` (answered by Staffing) and not on the event: the ticket follows who is crew now. `admission:normalize-crew-tickets` also releases the ticket locks that revoked crew tickets still hold (the retry of a release that failed after its commit) and names every revoked duplicate that held a lock.
| `TicketTokenIssued` (not planned, #24) | A scannable token is minted or rotated. Not planned: tickets are not rotated on cancellation — the token stays as issued and revocation reaches the doors through the entrance delta feed (`KIND_REVOKED`, ADR-0033), which `AdmissionRevokedOnRefundTest` and `useDoorSession.revoked.test.ts` pin end to end | `admission_id`, `token_id`, `issued_at`, `supersedes_token_id` (nullable) |
| `BadgeIssued` | A badge is produced or reprinted at the venue. `reprint` is derived from the issuance ledger, not supplied by the caller. Carries no holder name — a run of reprints is the shape of a lost badge and worth seeing, but the payload stays PII-free | `issuance_id`, `admission_id`, `event_id`, `brand_id`, `badge_template_id` (nullable), `issued_by_user_id` (nullable), `reprint`, `issued_at` | implemented |
| `AdmissionCheckedIn` | A scan is accepted at a checkpoint. **`registration_id` is load-bearing beyond this module**: ADR-0037 blocks a refund on a checked-in admission, and D-COM-15 settles that Commerce answers that from its own read model fed by this event — never by reading Admission's tables. Slice 7's refunds were blocked until this shipped. `conditions_checked` is what door staff answered to this holder's document checks (ADR-0066 §6.4): `[{key, outcome}]` with `outcome ∈ confirmed\|refused`, empty for every scan that checks nothing. Registration stamps its own assertion from it and **a refusal revokes nothing** (T-8, ADR-0005) | `check_in_id`, `admission_id`, `registration_id` (nullable — a crew badge has none, D-STF-01; widened additively by #333, Commerce's refund block skips a null), `event_id`, `brand_id`, `event_day_id` (nullable), `checkpoint_id` (nullable — the console checkpoint's id for a console check-in, attendee-list design §3.1), `direction`, `scanned_at`, `conditions_checked` | implemented |
| `AdmissionCheckInCancelled` | A door check-in was undone within five minutes on the device clock (entrance PWA design §5.4, D-ENT-06), raised by `Actions\CancelCheckIn` after commit. `remains_checked_in` says whether the admission still has a standing `in` row (another device's, or an earlier day's): Commerce's refund block and Competition's door presence undo their `AdmissionCheckedIn` projection only when it is false. **Auditable** (`admission.check-in-cancelled`) | `check_in_id`, `admission_id`, `registration_id` (nullable), `event_id`, `brand_id`, `device_id` (nullable), `operator_user_id` (nullable), `remains_checked_in`, `scanned_at`, `cancelled_at` | implemented |
| `ConsoleCheckInRecorded` | An operator checked a ticket in or out from the console (#329, attendee-list design §3.1) and the shared core wrote a row, accepted or rejected. **Auditable** (`admission.console-check-in` / `admission.console-check-out`, subject the admission, context `result`, `reason_code`, `check_in_id`); dispatched after commit. A console attempt refused before anything was written (already in, not in, unanswered or unknown door checks, a ticket of another event) raises nothing | `check_in_id`, `admission_id`, `event_id`, `brand_id`, `actor_user_id`, `direction`, `result`, `reason_code` (nullable) | implemented |
| `CheckInRejected` | A presented token is refused. A first-class event, not a swallowed error — the audit trail records why | `check_in_id`, `admission_id` (nullable — a bad signature never resolves to one), `event_id`, `brand_id`, `checkpoint_id` (nullable), `reason_code`, `scanned_at` | implemented |
| `EntrancePickupLookedUp` | A device at a pickup point looked up a pre-order by its pickup code (ADR-0087 point 10). **Auditable** (`admission.entrance-pickup-lookup`, subject the device, actor `admission:entrance-device`); the code is never in it. After commit | `device_id`, `checkpoint_id`, `event_id`, `brand_id`, `operator_user_id` (nullable), `operator_label` (nullable), `found` | implemented |
| `CheckInBatchSynchronized` | A device delivered its buffered scans. `duplicates` counts scans already recorded — the normal shape of a reconnection replay, not a fault | `device_id`, `event_id`, `brand_id`, `accepted`, `rejected`, `duplicates`, `synchronized_at` | implemented |
| `AdmissionCheckedOut` (proposed) | A holder is scanned out. Recorded today as a `direction: out` check-in; a distinct event only if a consumer needs one | `admission_id`, `checkpoint_id`, `device_id`, `checked_out_at` |
| `ParticipantAdmitted` | A signed-in participant's hub access went false→true (D-HUB-01): their first accepted scan at the event, or the first scan of a new day on a `once_per_day` event. This is what opens `/live` for them — Platform projects it into its own read model and never reads `admission_event_presence` (ADR-0004). `window_ends_at` null means open until the event concludes; the display fields are nullable because an event may have no day calendar and the summary may not be projected yet | `user_id`, `event_id`, `brand_id`, `admission_id`, `admitted_at`, `window_ends_at` (nullable), `day_label` (nullable), `event_name` (nullable), `event_slug` (nullable) | implemented |
| `ParticipantPresenceChanged` | A participant's `last_direction` changed — scanned in, or checked out at the desk (D-HUB-02). "On site" is a badge, never a gate: this event does not touch hub access and consumers must not derive it from here. Community's Checked-In presence (D-HUB-03) reads this | `user_id`, `event_id`, `brand_id`, `direction` (`in`\|`out`), `changed_at` | implemented |
| `ParticipantHubAccessEnded` | A participant's hub access went true→false. `reason` is `HubAccessEndReason`'s backing string — `day_ended` (a once-per-day window closed; the next day's accepted scan re-admits them), `concluded`/`cancelled` (the event did), `revoked` (the admission that let them in was — unless another admission of theirs still stands, in which case the row moves over to it, access never lapses, and `ParticipantAdmissionReplaced` is emitted instead of this event) | `user_id`, `event_id`, `brand_id`, `reason`, `ended_at` | implemented |
| `ParticipantAdmissionReplaced` | The admission behind a participant's hub access was revoked and another admission of theirs at the same event still stood, so the presence row moved over to it. Access never lapsed — no `ParticipantHubAccessEnded` accompanies this, and **nobody may derive access from it**. It exists because consumers *mirror* `admission_id`: Platform's `platform_hub_access` carries it and Resources builds the hub's seat link out of it, so a silent re-point would leave that link naming the revoked admission. `admission_id` is the **surviving** one | `user_id`, `event_id`, `brand_id`, `admission_id`, `replaced_at` | implemented |

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `BrandCreated` | Platform | A brand can issue tickets from its first minute (#287): `MintEntranceSigningKeyOnBrandCreated` mints the brand's Ed25519 entrance signing key (ADR-0033) if it has none that can still sign. Without one `IssueAdmissionToken` refuses to sign at all, so the first ticket download of every brand was a 500. Idempotent — a replay never retires a working key — and only half the fix: brands built without going through `Platform\Actions\CreateBrand` are covered by `admission:rotate-signing-key --all` on the deploy path |
| `RegistrationConfirmed` (proposed) | Registration | The trigger: issue one admission per granted admission in the payload, with the granted role — and, since ADR-0066, stamp `entry_condition_keys` on each of them as opaque scalars (D-ADM-06) |
| `RegistrationAmended` | Registration | Grants were added to an already-confirmed registration (ADR-0036): issue **exactly the delta**. Idempotency is keyed on `amendment_id` (null for the original confirmation) rather than "does this registration have any admissions?", which would swallow every amendment |
| `EventDaysChanged` | Event | Projects the event-day calendar into `EntranceEventProfile` so a door can resolve the current day locally (D-ADM-04, ADR-0033). Replaces rather than patches — the payload always carries the complete set |
| `EventReentryPolicyChanged` | Event | Projects the re-entry knob into the same read model (D-ADM-03). Without it the door could not evaluate re-entry offline, and Admission may not read Event's models (ADR-0004) |
| `RegistrationCancelled` (ADR-0057 point 6) | Registration | Revoke the admissions that registration produced — `AdmissionState::Revoked`, one `AdmissionRevoked` each, and a `KIND_REVOKED` entry in the entrance delta feed so offline doors (ADR-0033) stop admitting them. An admission with an accepted check-in is kept: attendance happened, and money owed after the fact is Commerce's receivable, not the door's. This is the only path by which a cancellation reaches Admission; there is deliberately no listener on `PaymentReversed`, because a door that evaluates payment is ADR-0005's prohibition |
| `RegistrationQuantityReduced` (D-REG-15) | Registration | The act got **smaller**, so exactly `removed_grants`' admission units end. `RevokeUnitsForRegistration` picks them cheapest-first — unassigned, unclaimed and unseated before unassigned-with-a-live-claim-link, whose link is revoked with the admission — and never an admission with a holder, a row in `admission_seats` or an accepted check-in. Fewer free than asked for is a **refusal**: `NotEnoughFreeAdmissionsException` naming how many there are, thrown from a synchronous listener inside Registration's own transaction, which rolls the whole reduction back and stops Commerce's queued refund from ever being pushed. Idempotent per `admissions.reduction_id`, the subtractive twin of `amendment_id`; reason `registration_quantity_reduced`, with N × `AdmissionRevoked` and N `KIND_REVOKED` delta rows |
| `UserRegistered`, `UserProfileUpdated` | Identity | Maintain `Models\Person`, the holder-name read model the ticket and the badge fallback both read (ADR-0061). Backfilled by `identity:replay-profiles` |
| `EventCreated`, `EventRescheduled`, `EventDetailsUpdated`, `VenueAssigned`, `VenueUpdated`, `VenueUnassigned` | Event | Maintain `Models\EventSummary` (`admission_event_summaries`): times and timezone from the first two, venue label from the venue events, name/slug patched (not replaced) from `EventDetailsUpdated`. Backfilled by `event:replay-details`, which since this feature also re-fires `VenueAssigned` for each event's primary venue |
| `RegistrationConfirmed`, `RegistrationCancelled`, `RegistrationStandingAnnounced` | Registration | `ProjectRegistrationSummary` (#329): maintain `Models\RegistrationSummary` (`admission_registration_summaries`), the attendee list's ticket type and the registration's status, from `RegistrationConfirmed.registration_type_name` and the standing announcement's trailing `registration_type_id`, `registration_type_name` and `status`. Backfilled by `registration:announce-standing`; only a projection listens to that event |
| `RegistrationOwnershipAnnounced` | Registration | Backfills `admissions.buyer_user_id` for rows that predate the column — the replay-safe counterpart to `RegistrationConfirmed`/`RegistrationAmended`, which already carry `registrantUserId` going forward |
| `UserAnonymizationRequested` (proposed) | Compliance | Hand the request to this module's `src/Gdpr/` handler; check-in records are attendance data and need an explicit answer |
| `AdmissionLockRequested`, `AdmissionLockReleased` | Platform (dispatched by the origin module — Competition, Commerce) | Ticket locks (ADR-0085): `LockAdmissionOnLockRequested` and `ReleaseAdmissionLocksOnLockReleased`, both **synchronous**, so the lock exists (or is refused) when the origin's `event()` returns. Declared in Platform so that this module listens to one pair of events whoever asks and imports no asker |
| `AdmissionRevoked` (own) | Admission | `ReleaseLocksOnAdmissionRevoked`, synchronous: every revocation path releases the revoked admission's ticket locks in its own commit and announces `AdmissionUnlocked` (`revoked`) |
| `ResourceBookingConfirmed`, `ResourceBookingReleased`, `ResourceBookingStanding` | Resources | `ProjectAdmissionSeat` (#292 §5): maintain `Models\AdmissionSeat` (`admission_seats`) — the place bound to an admission, for the ticket page and the ticket PDF — from a *confirmed* booking that names an `admissionId`, deleted again when that booking is released; a booking naming a registration only goes to `admission_registration_seats` (#103). Since #615 both store the event's trailing `seatRowId`/`seatRowLabel`. A hold never reaches a ticket; a booking naming no admission is nobody's seat here |
| `StationChanged` (ADR-0086, D-ADM-09) | Resources | `ProjectEventStation` keeps `Models\EventStation` (`admission_event_stations`), the station read model a door's `station_id` is shown and checked against. One upsert keyed by the station id alone (the row's primary key), `brand_id` from the payload, a rival insert absorbed in a savepoint, a removed station kept with `removed` set; ungated. Backfilled by `resources:replay-stations` |
| `EventConcluded`, `EventArchived`, `EventCancelled` | Event | `ProjectEventSummary::handleConcluded()` / `handleArchived()` / `handleCancelled()` (D-ADM-10, ADR-0092): stamp `admission_event_summaries.closed_at` with the event's own instant, keep the first stamp, create the row when it is missing. Synchronous, so the very next holder change is refused. Backfilled by `event:replay-details --with-state` (the current lifecycle state only) |
| `EventConcluded`, `EventCancelled` | Event | `EndHubAccessOnEventClosed` (D-HUB-01, design §4.2): a closed event has nobody inside it any more, so every `EventPresence` row of it loses `hub_access` — `concluded` or `cancelled` by which door it left through — and one `ParticipantHubAccessEnded` fires per row. Queued after commit, like the presence projection: both events fire inside the admin's transaction and a big event's sweep is thousands of rows |

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

The catalog covers: viewing admissions, issuing and revoking them, assigning or
reassigning holders, performing check-in and check-out, printing and
reprinting badges, managing checkpoints and entrance devices, and reading the
check-in log. Door staff need a narrow set — scan and print — and nothing else;
that separation is the reason the check-in capability is distinct from the
management ones.

`CheckInAttendees` (`admission.check-in-attendees`, #329) is the console
desk: the attendee list, the ticket page and checking a ticket in or out by
hand. It is apart from the door, which checks no user capability, because the door never sees a name
(ADR-0033) and the desk does. The **Einlass** default role grants only it
(D-ATT-06): #334 is closed by #163 (Einlass default role
`admission.entrance-desk`). Brand roles resolve on the admin host (ADR-0029
amendment) and Platform appends `platform.access-admin` to every brand
default (ADR-0045 amendment), so door staff holding Einlass on a brand open
that brand's attendee list and ticket pages and nothing else. Operator Admin
and Brand Admin hold it through their full grants.

**Authorization is ADR-0015 (spec 2026-10-05 Part D; step-2 addendum 2026-10-18).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. A person's own reads (`HeldAdmissionsQuery`, `ManagedAdmissionsQuery`, `OwnAdmissionQuery`, `OwnHeldAdmissionQuery`, `BoughtRegistrationAdmissionsQuery`, `ManagedAdmissionQuery`, `LiveClaimLinkQuery`, `ClaimLinkQuery`) declare `Capability::Authenticated`; a stranger's ticket page, ticket PDFs, holder and invite routes answer 404. `AssignHolder` and `UnassignHolder` accept the buyer or a console user holding the assign or reassign capability for the brand (they absorbed `GuardsHolderActor`); `RevokeEntranceDevice` serves the console and the device's own self-revoke. Console Queries narrow to the console brands (`ScopesToOperator` and `FindsManagedAdmission` are gone); the Entrance tabs are offered by their Query's capability. The door API keeps its bearer-token middleware (`EnsureEntranceDevice`) and dispatches as `admission:entrance-device`, which the audit entries of the door devices name as their actor (the device id stays in the event context). The pickup mode adds no capability (D-COM-31): its two Actions admit only that actor, and only for a device whose checkpoint is a pickup point (`Concerns\HandsOverAtPickupPoint`). Services that are no operation moved out of `Actions/`: `Tokens\IssueAdmissionToken`, `Tokens\VerifyAdmissionToken`, `Tokens\ClaimLinkUrl` (the claim link's URL and lifetime), `Support\EvaluateAdmissionValidity`, `Projections\ProjectEntranceEventProfile`, `Projections\ProjectEventPresence`, `Doors\ResolveScannedAdmission`, `Doors\EntranceSearchResults` and `Lookups\AttendeeFilterOptions`. The issuing, revoking, signing-key and door Actions are inner Actions only the system may dispatch, as `admission:issue-for-registration`, `admission:revoke-for-registration`, `admission:revoke-units`, `admission:crew-issue`, `admission:crew-revoke` and `admission:signing-key`; the ticket-lock Actions (ADR-0085) likewise, as `admission:lock`, `admission:unlock` and `admission:release-locks`. The attendee export records its audit row in `ExportAttendees`. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Console dashboard

Two cards on the console start page (step-2 addendum §4), each behind a Query with `admission.view-admissions` — the Entrance Desk role does not hold it and sees neither. **Checked in today** (live, next-event zone, `EventAdmissionStatsQuery`): for each brand whose next event is running (Event answers through Platform's `Dashboard\EventTimeline`), guests with a standing `in` scan on the current event day against guest tickets — exactly the event desk's figures from `Stats\EventAdmissionStats`, so a guest who stepped out still counts; crew and revoked tickets are neither. **Turnout per event** (trends, cached five minutes, `TurnoutQuery`): every event that ended in the period, guests with any standing `in` scan against guest tickets, one pair of bars per event; an event without guest tickets is left out. The next-event and checked-in cards follow the event's lifecycle state, so organisers must press Start and Conclude: an event never started shows no check-ins, and one never concluded stays "next".

## Console search (0.41.0 — ADR-0099)

Tickets are searchable across events from the console (#677): `Search\TicketSearchSource` reads `AttendeeSearchQuery`, the cross-event counterpart of `AttendeeListQuery` under the same `check-in-attendees`, matching the same columns (`AttendeeListQuery::SEARCH_COLUMNS`); every hit is `personal` and opens the ticket page. The attendee list itself stays per event.

## Activation

**Core tier: always active.** Every brand needs Admission and no Pennant
feature gates it: a brand that registers people but cannot let them in has
half a system. The module self-registers everything through
`AdmissionServiceProvider` at boot (ADR-0003).

The entrance client is deployed separately because it must work offline, but it
is not a separately activated module — it is a client of this module's
entrance API, and the API lives inside the monolith like everything else.

## Open questions

1. ~~**Offline validation model.** Whether the door client verifies a
   cryptographically signed token without any local list, or downloads a
   manifest of valid admissions and checks membership. This decides token
   format, revocation latency, and how much data sits on a device at the venue.~~
   **Settled by ADR-0033 (decision log Round 6, D-COM-06, Option C):**
   signature verification plus a PII-free revocation/checked-in delta feed.
2. ~~**PII on the device.** How much holder data an offline client may hold,
   for how long, and what happens if a device is lost — a GDPR question to
   settle with Compliance before the client is built.~~ **Settled by
   ADR-0033:** zero PII on devices by default. Holder-name display is a
   separate opt-in feature with its own Compliance decision later.
3. ~~**Duplicate and conflicting scans.** The resolution rule when two offline
   devices both accept the same token, and whether a duplicate is an error, a
   warning, or a legitimate re-entry.~~ **Settled by ADR-0033**, together with
   D-ADM-03 below: the offline model's delta feed carries checked-in state
   across devices, and whether a repeat scan is a conflict or a legitimate
   re-entry is governed by the event's re-entry policy knob, not treated as an
   error by default.
4. ~~**Re-entry policy.** Whether check-in is once-only, once per day, or
   unlimited, and whether that is a property of the admission, the checkpoint,
   or the event.~~ **Decision log Round 6 (D-ADM-03):** unlimited by default;
   **the event** carries the policy knob (once-only / once-per-day /
   unlimited). Checkpoints stay policy-free.
5. ~~**Validity windows.** Whether day-scoped and partial-event admissions are
   a first-class concept from the start, or a later addition on top of a
   simple from/until pair.~~ **Decision log Round 6 (D-ADM-04, user
   override):** first-class at release — an event-day concept with per-day
   admission validity, not just a from/until pair. Event owns the event-day
   concept; see the paired decision in Event's SPEC.
6. **Badge rendering — partially settled.** **Settled by ADR-0035:** badge
   assets (logos, backgrounds) come from Platform's media library, referenced
   by ULID. ~~**Still open:** where the badge *layout* itself lives —
   Admission templates, Platform's block/theming layer, or a print service.~~
   **Decision log Round 7 (D-ADM-05):** Admission owns per-event
   `BadgeTemplate` entities — a typed layout definition, assets referenced
   from Platform's media library by ULID (ADR-0035), server-rendered to PDF
   via the same dompdf pipeline Commerce uses. **Replaced (D-BDG-27, ADR-0105):**
   the console badge is gone; the uploaded A6 PDF takes its place.
7. ~~**Unassigned admissions.** Whether the placeholder for a not-yet-named
   group attendee is created here on confirmation or held in Registration
   until a person exists (paired with the same question in Registration's
   SPEC).~~ **Settled by ADR-0032 (decision log Round 6, D-COM-09):** Admission
   holds holder-less placeholders, issued on confirmation (blesses the Phase 1
   implementation); names attach later via claim links.

## Badge rules (#759, D-BDG-14 to D-BDG-31, ADR-0105)

- Table `admission_badge_rules`: one row per overriding level (brand, crew of the brand, event, crew of the event, ticket type of an event); NULL inherits. `Labels\BadgePolicy` answers "does this ticket get a label?" and "does it get the A6, by which routes?" at every use (ticket page, `QueueFirstLabel`, `FetchLabelJobs`, download, console, door feed), never stored per ticket (D-BDG-19). Order: ticket type, crew of the event, event, crew of the brand, brand.
- **Without a rule, as today, switchable:** `admission.badges.without_rules` (env `ADMISSION_BADGES_WITHOUT_RULES`): `today` (default) gives every holder a label at the first check-in and the ticket page its label section, as before the rules; `off` is D-BDG-17, nothing until the brand's rules are saved. **The A6 is off without a rule in both modes.**
- Label fields per brand, overridable per event: `always`, `choice` (with a default) or `never` for username, name, seat, ticket type, social handles and the profile QR (`Labels\BadgeFieldConfig`). Until a table is saved the QR follows the Username switch; afterwards it is a field of its own and still needs a username. Crew always shows its role.
- **A6** (columns `a6_enabled`, `a6_routes`, `a6_media_id`): `enabled` and the routes `download`, `entrance`, `batch` inherit separately down the same chain; the PDF is the event's, else the brand's. The upload (`Actions\SetBrandBadgePdf`, `SetEventBadgePdf`) checks two A6 pages turned the same way (`Documents\A6BadgeDocument`, FPDI; a PDF with compressed cross-reference streams is refused with a hint to save it as PDF 1.4). Copies are made with FPDI, marked TESTSYSTEM off production, nothing is stored (`Documents\A6BadgeSource`).
- Routes: **download** `GET /my/tickets/{admission}/badge.pdf` for holder and buyer, 404 unless the rule gives the route; the first download is the ledger line. **Console** `GET /admin/admissions/{admission}/a6` (`PrintA6Badge`, `print-badge`) always works for a valid ticket and audits `admission.a6-printed-against-rule` when the rules say no (D-BDG-26); the ticket page shows a notice first. **Batch** `GET /admin/events/{event}/attendees/a6?scope=pending|listed` (`PrintA6Batch`): one PDF, a copy per ticket, one ledger line each, at most 300; `pending` is the tickets whose rules give the batch route and that have no A6 yet. **Entrance**: the first check-in also queues a job with `medium = a6` (`QueueFirstLabel`), only for a station whose client reported `prints` containing `a6`, only while the visitor has no A6 (a download counts), and the job stops while waiting when the rule no longer gives the route. API: the job lists `medium`, `document_url`, `GET /api/label-station/jobs/{id}/document` serves the PDF; `POST /api/label-station/status` accepts `prints`. A station that never reported it (every client up to 1.2.0) prints labels only; `api_version` stays 1.
- Brand rules: card on the brand page with the PDF upload, `SaveBrandBadgeRules`, `platform.manage-brands`. Event overrides: Einlass tab "Badges and labels" with every ticket type of the event (Platform's `Sales\EventTicketTypes`, which Registration binds), crew, the overview and the event's PDF, `SaveEventBadgeRules`, capability `admission.manage-badge-rules` (given to the Entrance Desk role; run `permissions:sync`). Audit actions `admission.badge-rules-saved`, `admission.badge-pdf-set`, `admission.badge-pdf-removed`, `admission.a6-batch-printed`.
- **The door** (D-BDG-24): the entrance feed carries `badge_handouts` (`Doors\BadgeHandoutTable`): per ticket type, crew and a default, `label` and `a6` (`printer`, `batch`, `download`, `none`). It is `null` until the brand has a rule, and a door then shows nothing. A scan carries ids only, so the PWA shows the crew answer for crew, and for others the table's answer when every type agrees; a check-in by name knows the type's name. Where the types differ and the type is unknown the door shows nothing rather than a guess. Giving the door each ticket's type id needs a new delta kind that a cached bundle would store over a revoked row: do it client first, in a later release.
- **Label batch** (#801, D-BDG-32..34): `POST /admin/events/{event}/attendees/label-batch` (`RequestLabelBatch`, `print-badge` and the attendee list): one `reprint` job per valid ticket of the list (or only those missing a label) at one label station of the event, in the list's order, at most 300; one audit entry `admission.label-batch-requested`. The dialog's counts come from the optional page prop `labelBatch` (`LabelBatchTargets`).
- Metrics: `admission_badges_issued_total{brand,medium,route,reprint}`, on the sale dashboard's "Badges and labels" row. No alert: a rule set to "off" is a state the label stations tab warns about, not a fault.
- `Support\RecordBadgeIssuance` is the one place the ledger is written.
