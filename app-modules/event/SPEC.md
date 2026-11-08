# Event — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Event owns the concrete occurrence a brand puts on: its identity, its dates, its
lifecycle state, and the venue it happens at. It absorbs LanCore's Event and
Venue domains, with Venue deliberately demoted to a sub-concept rather than
promoted to a module of its own. Event is the axis almost everything else hangs
off — registrations, admissions, resource bookings, shifts, schedule items and
tournaments all carry an `event_id` as a plain ULID (ADR-0014). That makes
restraint the design goal: the more Event owns, the more every other module is
tempted to reach into it. LanCore's Event domain imported twenty-one foreign
models (lessons-from-lancore #1); this one imports none.

## Owns

- **Event**: name, slug, brand association via `BelongsToBrand` (ADR-0010),
  start and end, timezone, a short public description, and the canonical
  timeframe other modules ask about. An optional `legacy_slug` (#309) keeps
  the slug an older system published the event under: `GET /events/{legacy}`
  answers 301 onto the canonical `slug`, which stays the only one rendered.
  The legacy match ignores case; the canonical one does not.
- **Event lifecycle** as explicit states with transitions modelled as Actions:
  draft, announced, published, running, concluded, archived — plus cancellation
  as a first-class transition with a reason, not a soft delete. **Concluding
  (D-EVT-17)** is legal from `running`, and from `published` or `announced`
  once the event's end has passed (`Event::hasEnded()`: the wall-clock end read
  in the event's zone, ADR-0027, is not after now). It goes in one step: no
  `StartEvent`, no `EventStarted`, the same `EventConcluded`. Before the end,
  `published` and `announced` cannot conclude (`IllegalEventStateTransitionException`);
  `draft`, `concluded`, `archived` and `cancelled` never can. The console
  dashboard offers "Conclude" for such an event, so a past event that was never
  started needs no detour through "Start".
  **Undoing a start (#672)** is `UndoStartEvent`: `running` → `published`,
  `publish-event` and the same row rule as `StartEvent`, in a transaction, legal
  from `running` only. It emits its own `EventStartUndone` (not a second
  `EventPublished`, whose Registration and Resources listeners stamp "first went
  public" and bump caches) and is audit-logged (`event.start-undone`, the actor
  user in `actor_user_id`). Agenda, Competition and Staffing project it back to
  `published`; check-ins stay. From `running` the console offers `undo-start`,
  `conclude`, `cancel`. Concluding, cancelling and archiving stay one-way.
  **Confirmation (#672).** No lifecycle button posts by itself: each opens a
  dialog naming the event, its date and the consequences, with the focus on
  Cancel and no submit on Enter. Conclude, Cancel and Archive also need the
  event's name typed (case and edge spaces ignored); Cancel's reason code is
  asked in the same dialog. Start warns, without blocking, when the start is
  more than a day away (date and day count on the event's own clock). The
  consequence texts are read off the Actions and the listeners of the other
  modules: no lifecycle transition sends a mail. Built on the `AlertDialog`
  components as `components/EventTransitionDialog.vue` rather than the shared
  `ConfirmHost`, which has no typed input.
  **Archiving** is legal from `concluded` and from `cancelled`, and the console
  dashboard offers "Archive" for both: a called-off event is put away the same
  way as one that took place.
- **Venue** as a sub-concept of Event: postal address, geo coordinates of the
  building *and* of its entrance, access and arrival notes, how to get there by
  public transport, opening times of the site, parking spots and loading zones
  (each a label with an optional address and coordinate pair, behind one typed
  cast), a seat plan reference, a description, and an ordered set of pictures
  from the brand's media library (ADR-0035) with one primary — held as media
  ULIDs with usage bookkeeping, never files. A venue is brand-owned and
  reusable across that brand's events, and carries a per-brand unique `slug`
  naming its public page.
- **How event times reach the browser** (ADR-0027, ADR-0088, D-PLT-19 to
  D-PLT-21): the stored wall clock never travels as a pre-formatted string.
  The public landing page (`Data\EventLandingData`, cached 60 s in the event's
  scope), the public list (`Data\PublicEventSummaryData`), the event-hero block,
  the console list and dashboard, and the token API send `startsAt`/`endsAt` as
  `startsAtInstant()->toIso8601String()` — ISO 8601 with the zone's offset —
  beside `timezone`; the pages word them with `formatEventRange()` /
  `formatEventDateTime()` from `@/lib/datetime` on the event's own clock and in
  the reader's language, naming the zone only to a reader whose clock differs.
  The console edit form is the one consumer that keeps the wall-clock parts
  (`EventData`, `Y-m-d H:i:s`), because it edits the promise itself. A venue's
  opening times are bare `HH:MM` wall clocks and print through `formatTime()`.
- **Event visibility**: whether an unpublished event is reachable by direct link,
  and the public landing route resolved on the brand's own domain. A **venue**
  has no visibility of its own: `GET /venues/{venue:slug}` resolves exactly
  while at least one event assigned to that venue is itself visible on its
  landing page (`Venue::isPubliclyReachable()`, the query form of
  `Event::isVisibleOnLanding()`), and 404s otherwise — a venue an operator
  keeps for next year stays a console record. The page links back from each
  event landing page's venue list, where the venue also wears its primary
  picture. "Open in maps" (D-EVT-18) is a choice of plain links to the
  entrance's coordinates, falling back to the building's, and the same for each
  parking spot and loading zone that has a pair of coordinates. `Data\MapLinksData`
  builds the URLs on the server (OpenStreetMap, Google Maps, Apple Maps and a
  `geo:` URI, a name as label where the target takes one); the page picks the
  main link by device, which the browser tells it after mount: the system app
  picker through `geo:` on Android, Apple Maps on iOS, OpenStreetMap in a new
  tab on a desktop. Without JavaScript it stays OpenStreetMap. An "Open with …"
  menu (a native `<details>`) lists OpenStreetMap, Google Maps and Apple Maps
  on every device. Nothing is embedded, fetched or preloaded, so no map
  provider receives a request until the person picks one; there is no map
  dependency.
- **The event's days**, including **when a day ends for the people inside it**
  (`event_days.day_ends_at`, D-HUB-01): a nullable `HH:MM` string, null meaning
  00:00 of the following day, so a LAN day that runs until 03:00 keeps the
  live hub open until 03:00 instead of losing it at midnight. Stored as text
  rather than a `time` column so the value round-trips unchanged through the
  days editor, `EventDaysChanged` and Admission's projection of it. Event owns
  the setting; what it *means* for a person's access is Admission's — the
  date a scan belongs to is still `dayCovering()`'s answer, unchanged, and
  `day_ends_at` only fixes when that day's access window closes.
- **The live hub's per-event composition** (`event_hub_layouts`,
  `Models\EventHubLayout`, design 2026-09-22 §6, D-HUB-06). One row per event:
  the order and visibility of the cards and links Platform's registry holds,
  as opaque keys (`Data\HubLayoutEntryData`), plus `hub_replaces_home` — the
  operator's choice to let the brand's home page be the hub for signed-in
  admitted members while this event runs. Written whole on every save by
  `Actions\SaveEventHubLayout`, from the admin page
  `admin/events/{event}/hub` — behind `Permission::UpdateEvent`, the same
  capability that edits the event itself — which lists what Platform's
  `HubCatalogue` reports. Event owns *which* cards and in which order; it owns
  neither the cards themselves nor the page they render on, and it stores
  Platform's keys rather than Platform's objects (ADR-0004).
- **The event's own descriptive metadata** used by other modules for display:
  name, dates, timezone, venue city. Modules keep this as read models built from
  Event's events rather than querying Event tables.
- **The `event-hero` block's capacity bar** (D-EVT-16, #623). The block's
  stored payload (`Data\Blocks\EventHeroBlockData`) is the event's ULID and
  `showCapacity`, the "Show capacity" switch: off for a new block and for every
  block that predates it — a missing key reads false through the Data default,
  so no data migration exists and an old payload validates and saves as false.
  With the switch on, `Data\Blocks\EventHeroResolvedData.capacityPercent` is
  the share of seats taken, `floor(taken * 100 / total)` capped at 100 (so
  "100 %" means sold out), and the hero draws a bar with the label "73% of
  seats taken" (`components/EventCapacityBar.vue`: a `progressbar` named by its
  visible label, design tokens only, over the banner and without it). Event
  owns the switch and the drawing, not the numbers — capacity stays
  Registration's (see below): the block asks Platform's
  `Sales\EventCapacity::forEvent(brandId, eventId)`, which Registration binds
  with the `ticket-stats` block's event-wide figures (so the hero and that
  block always agree) and which answers null without Registration. It asks
  only when the switch is on; null — no ceiling, an event that is not publicly
  listed, no registration types, no Registration — draws no bar. The block
  stays `ViewerIndependent` and does not implement `LimitsCacheTtl`: the figure
  is as old as the ticket-stats snapshot (30 s) plus the composition cache and
  the guest page cache (`platform.page_cache.ttl`, 60 s each by default), the
  same seconds-to-a-few-minutes as the ticket-stats block, and a capacity has
  no moment at which it flips.
- **The public calendar download** — `GET /events/{event:slug}/calendar.ics`
  (public, unauthenticated, 404 for an event that is not publicly visible,
  matching the landing page). The RFC 5545 encoding itself is Platform's
  `Calendar\CalendarFile::forEvent(...)` (ADR-0061): Event calls it with its
  own scalars — name, description, `starts_at`/`ends_at` converted through
  `startsAtInstant()`/`endsAtInstant()`, `timezone`, the primary venue's
  name and city, and the public event URL — the same scalars-in-bytes-out
  shape every module already uses for `MediaLibrary`. Registration's own
  `registration_event_summaries` carries the same shape for the
  confirmation mail's attachment; Admission keeps a second copy for the
  ticket's event band. Three read models of the same facts, not three
  owners of them — neither consumer may read Event's models directly
  (ADR-0004).

- **LAN Party Publishing (D-PUB-01, D-PUB-02, ADR-0100, #757)** — the brand's
  LPPS v2 document at `GET /.well-known/lan-party.json` (the `lean` route group:
  no session, no cookie; 404 until the brand switches it on; `public, max-age=300`,
  open to any origin; built at most every five minutes per brand). Two additive
  tables: `lpps_brand_settings` (the switch, the Steam group and the Discord invite,
  one row per brand, saved by `SaveLppsBrandSettings` under `platform.manage-brands`)
  and `event_lan_details` (one optional row per event: the standard's 0-15 bitsets
  for attendance mode, sleeping, alcohol, smoking, age and food policy, showers, the
  three speeds in Mbps, and the "not listed" switch; saved by `SaveEventLanDetails`
  under `update-event`, audited as `event.lan-details-saved`). The document is built
  by `Publishing\LanPartyDocument` from `PublicEventsQuery` narrowed to announced,
  published, running and cancelled events that have not ended and are not marked, each
  nested under its primary venue (an event with no venue is left out). Capacity and
  tickets are asked of Platform's `Sales\EventCapacity` and `Sales\PublicTicketOffers`
  (Registration binds both), never read. While the switch is on the brand host's head
  carries the `rel="alternate"` discovery link.

## Does not own

| Nearby concept | Owned by |
|---|---|
| Brand, domains, theme, module activation, static brand pages | Platform |
| Registration types, their axes, quotas, the commercial act | Registration (ADR-0005) |
| A person's access right, badge, check-in | Admission (ADR-0005) |
| Seats, rooms, booths, devices and their time-dimensioned bookings | Resources — capacity is not an attribute of an event |
| Programme items, talks, timetable | Agenda |
| Tournaments, matches, results | Competition |
| Game server provisioning for an event's matches | GameOps (ADR-0012) |
| Volunteer teams, shifts, assignments | Staffing |
| News and announcements about the event | Content |
| Orders, invoices, prices, payment terms | Commerce (ADR-0006) |
| Sales windows, check-in windows, booking windows | the module that owns the process — Event owns only the event's own timeframe |
| Contracts with the venue operator, room rental, insurance | not modelled; out of scope |

The recurring temptation is capacity. "How many people fit" looks like an event
attribute and is not: quota is a standalone Registration entity, physical space
is a Resources concern, and the two answer different questions. The event hero's
capacity bar (D-EVT-16) shows a figure of Registration's and keeps none: it is
asked through Platform's `Sales\EventCapacity` contract at render time.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

| Event | Emitted when | Payload | Status |
|---|---|---|---|
| `EventCreated` | An event is created under a brand | `event_id`, `brand_id`, `slug`, `name`, `starts_at`, `ends_at`, `timezone`, `predecessor_event_id`, `visibility`, `banner_media_id` | implemented |
| `EventDetailsUpdated` | Name, slug, description, visibility or banner changes | `event_id`, `brand_id`, `slug`, `name`, `visibility`, `banner_media_id` | implemented |
| `EventAnnounced` | Draft → Announced: teased, not yet fully published | `event_id`, `brand_id`, `announced_at` | implemented |
| `EventPublished` | The event becomes publicly visible | `event_id`, `brand_id`, `published_at` | implemented |
| `EventUnpublished` | The event is withdrawn from public view | `event_id`, `brand_id` | implemented |
| `EventStarted` | Published → Running — doors open, an explicit operator transition (never clock-derived) | `event_id`, `brand_id`, `started_at` | implemented |
| `EventStateChangeRecorded` | Somebody changed an event's state (#672), for the audit log only: `event.announced`, `.published`, `.unpublished`, `.started`, `.concluded`, `.cancelled`, `.archived`; since #750 also `event.created`, `.updated`, `.hub-layout-saved`, `.venue-assigned`, `.venue-unassigned` and `venue.created`, `.updated`. Raised by the Actions, never by a replay | `action`, `event_id`, `brand_id` |
| `EventStartUndone` | Running → Published: a start was taken back (#672). Not a second `EventPublished`; audit-logged | `event_id`, `brand_id`, `undone_at`, `actor_user_id` | implemented |
| `EventRescheduled` | Start, end or timezone changes | `event_id`, `brand_id`, `starts_at`, `ends_at`, `timezone` | implemented |
| `EventCancelled` | The event will not take place | `event_id`, `brand_id`, `reason_code`, `cancelled_at` | implemented |
| `EventConcluded` | The event has ended: concluded from `running`, or from `published`/`announced` once its end has passed (D-EVT-17), in one step without `EventStarted`. Closes the event for ticket self-service (ADR-0092) | `event_id`, `brand_id`, `concluded_at` | implemented |
| `EventArchived` | The event is closed for all operations | `event_id`, `brand_id`, `archived_at` | implemented |
| `EventDaysChanged` | The event's day set changed (D-ADM-04). Always carries the COMPLETE current set — consumers replace, never patch | `event_id`, `brand_id`, `days` (list of `{day_id, date, sequence, label, day_ends_at}` — `day_ends_at` (`HH:MM`, nullable) joined the day entry additively for the live hub, D-HUB-01) | implemented |
| `EventReentryPolicyChanged` | The re-entry knob changed, **and at creation** — a consumer that hears only about changes never learns the policy of an event that was right from the start. Exists because ADR-0033 needs the policy decidable at a door with no network, and Admission may not read this module's models (ADR-0004). Carries the complete current value, like `EventDaysChanged` | `event_id`, `brand_id`, `reentry_policy` | implemented |
| `EventAttendeeListPolicyChanged` | The attendee-list switch changed, **and at creation** (ADR-0064 §6) — same shape and same reason as `EventReentryPolicyChanged`: Registration renders the list from its projection and may not read this module's models (ADR-0004). Carries the complete current value, `off`/`members`/`public` | `event_id`, `brand_id`, `attendee_list_visibility` | implemented |
| `EventSeatNamesPolicyChanged` | The switch for names on the public seat plan changed, **and at creation** (ADR-0089 §2) — the shape of `EventAttendeeListPolicyChanged`, for the same reason: Resources draws the plan from its projection and may not read this module's models (ADR-0004). Carries the complete current value | `event_id`, `brand_id`, `seat_names_public` | implemented |
| `EventHubLayoutChanged` | The operator saved the live hub's composition for an event (D-HUB-06). Carries the complete layout, never a diff, like `EventDaysChanged`: Platform replaces its projection row and forgets its cache. The card keys are Platform's registry keys, opaque here (ADR-0004) | `event_id`, `brand_id`, `cards` (list of `{key, visible}` in display order), `hub_replaces_home` | implemented |
| `VenueCreated` | A venue is created for a brand | `venue_id`, `brand_id`, `name`, `city`, `country_code` | implemented |
| `VenueUpdated` | Venue address or access details change | `venue_id`, `brand_id`, `name`, `city`, `country_code` | implemented |
| `VenueAssigned` | A venue is attached to an event (D-EVT-15: says whether it is the primary) | `event_id`, `venue_id`, `brand_id`, `name`, `city`, `is_primary` | implemented |
| `VenueUnassigned` | A venue is detached from an event | `event_id`, `venue_id`, `brand_id` | implemented |

`EventRescheduled` and `EventCancelled` are the two consumers care about most:
they invalidate schedules, shift plans, bookings and admissions across half the
system. `EventConcluded` is what starts retention clocks in Compliance.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `BrandArchived` | Platform | Archive the brand's events rather than leaving them reachable |
| `DataExportRequested` | Compliance | Contribute any organiser contact details held on an event to the export |
| `UserDeletionRequested` | Compliance | Anonymize organiser contact references; usually a no-op, and the handler says so explicitly rather than being absent |

And two Platform contracts, asked at build time and never listened to: `Sales\EventCapacity` and `Sales\PublicTicketOffers`, for the LAN Party Publishing document (#757).

Event keeps no read models of participant data. Anything it would want to
display about registrations or attendance is a query the *other* module answers
on its own page.

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Catalogue: `ViewEvents`, `CreateEvent`, `UpdateEvent`, `PublishEvent`,
`CancelEvent`, `ArchiveEvent`, `ViewVenues`, `ManageVenues`, and
`RescheduleEvent` (`event.reschedule-event`), which no code asks for any more:
date changes run through `UpdateEventDetails` under `update-event`.

**Authorization is ADR-0015 (spec 2026-10-05 Part D; step-3 addendum 2026-10-19).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. `AnnounceEvent`, `PublishEvent`, `UnpublishEvent`, `StartEvent`, `UndoStartEvent` and `ConcludeEvent` take `publish-event`, `CancelEvent` `cancel-event`, `ArchiveEvent` `archive-event`, `UpdateEventDetails`, `UnassignVenue`, `AssignVenue` and `SaveEventHubLayout` `update-event`, `CreateEvent` `create-event`, `CreateVenue` and `UpdateVenue` `manage-venues`, each with the console-brand row rule (`Actions\Concerns\ChecksConsoleBrand`; Event is not gateable, so there is no module-switch term; system actors pass). `CreateEvent` and `CreateVenue` take a brand id: it must lie in the console scope (a token's brand is fixed by `ResolveApiBrand`). `AssignVenue` also checks that the venue belongs to the event's brand. `UpdateEventDetails` saves details and days in one transaction through the inner Action `SyncEventDays` (`SystemOnly`, also called by `CreateEvent`), so an invalid day list changes nothing; `RescheduleEvent` had no caller and is deleted. Console endpoints find their row through `EventsAdminQuery` (`view-events`) or `VenuesAdminQuery` (`view-venues`) and their edit pages through `EditableEventQuery` (`update-event`) and `EditableVenueQuery` (`manage-venues`); the token API keeps `EventsQuery` and probes venues through `ManagedVenuesQuery`; the public landing page reads through `PublicEventsQuery`, dispatched as the system actor `event:public` for guests. The event dashboard offers only the lifecycle transitions the user may run. The navigation entries "Events" and "Venues" name `EventsAdminQuery` and `VenuesAdminQuery`. The demo seeders and the load-test fixture dispatch as `event:demo-seed` and `load-test:fixture`. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Console dashboard

One card on the console start page (step-3 addendum §4), behind `EventsAdminQuery` with `event.view-events` — Event declares no default roles, so today the Brand Admin and the Operator Admin see it. **Next event** (`event.next`, live, next-event zone, first in its zone): for each brand its next event as `Dashboard\EventsTimeline` answers it (the running event with the earliest end, else the published event with the earliest end that has not ended; all comparisons on instants, ADR-0027) — name, start and end in the brand's zone, and either "Running" (de: läuft) or the calendar days to the start (`TimelineEvent::daysToStart()`). The same reader answers Registration's, Admission's and Resources' cards through Platform's `EventTimeline` contract; it narrows by brand, state and date in SQL and decides on instants in PHP.

## Activation

Kernel module. Always active for every brand and not gateable: its provider sets
`$gateable = false` and its routes carry no `ensure-module` middleware. A brand
without events has nothing to run, and every gated module resolves its own
feature against an event's brand context, which requires the event to exist
unconditionally.

## Open questions

- ~~Editions and series: is "SXLan 2027 is the successor of SXLan 2026"
  modelled here as a predecessor reference, or is it left to naming
  convention? A reference would let Registration and Community carry state
  forward.~~ **Decision log Round 6 (D-EVT-14, user override of the
  naming-convention default):** a `predecessor_event_id` ULID reference from
  the start.
- ~~Can an event be co-branded, or does exactly one brand own it?
  `BelongsToBrand` assumes the latter; a joint event between two of the
  operator's brands would break the assumption.~~ **Decision log Round 6
  (D-EVT-15):** confirmed — exactly one brand per event. `BelongsToBrand`'s
  assumption stands; co-branding is not supported.
- ~~Multi-venue events, and purely online events with no venue: is Venue
  optional, or is there a null-venue representation? Partially settled:
  `Event::venue_id` is nullable, so a single event with no venue at all is
  supported today. Multi-venue (more than one venue per event) is still
  open.~~ **Decision log Round 6 (D-EVT-15, user override):** MULTI-venue
  ships at release — an event carries a venue list with a primary, not a
  single nullable `venue_id`. Zero venues (online-only) remains representable
  as an empty list.
- ~~Are event-local times stored in UTC with a display timezone, or stored
  wall-clock with the timezone as data?~~ **Settled by ADR-0027**: wall-clock
  local time plus an IANA `timezone` column. Conversion to instants happens
  only through the model's `startsAtInstant()`/`endsAtInstant()` accessors.
- ADR-0003 allows per-event feature scoping through Pennant. If Event is the
  scope object, does Event or Platform own the mapping from request to scope?
  **Decision log Round 6 (D-BATCH):** deferred — per-event Pennant scoping
  does not ship at release; mirrored in Platform's SPEC.

## Token API writes (#750, D-V1-18)

`/v1/brands/{brand}/events` creates and updates an event with the console's wall clock (`startsAt`, `endsAt` in the event's `timezone`), `events/{event}/hub` reads and replaces the live hub, `PUT`/`DELETE events/{event}/venues/{venue}` assign and unassign, `PUT venues/{venue}` changes a venue. The lifecycle is a colon on the event: `:announce`, `:publish`, `:unpublish`, `:start`, `:undo-start`, `:conclude`, `:cancel`, `:archive`, each the console button's Action, so the audit entry names the token (D-EVL-05). An event is a ULID or `slug:<x>`.

- **One-way changes (D-EVL-02).** `:conclude`, `:cancel` and `:archive` are API only (no MCP tool) and need `name` in the body: the event's name, trimmed and compared without regard to case, exactly as the console dialog compares what a person typed (`Support\ConfirmedEventName`, mirroring `transitionConfirm.ts`). Inner whitespace and every other character count. A missing or wrong name is a 422 on `name` and nothing changes; a caller without the capability gets its 403 first. `:cancel` also needs `reasonCode` (at most 64 characters, as in the console).
- **Start (D-EVL-03)** goes through when the event begins more than a day away and answers `warnings: [{code: "starts_more_than_a_day_away", message, days}]` (`Support\EarlyStartWarning`, the dialog's arithmetic). Every lifecycle answer is `{event, warnings}`.
- **Undo start (D-EVL-04)** is allowed as in the console and audited as `event.start-undone`.
- **No lifecycle call mails anyone.** The listeners of other modules only project state, close rooms, start retention clocks and (Admission, queued) end hub access. All of these Actions are `DryRunSafe`: a dry run rolls the database back, queued work is faked and the after-commit pushes and cache bumps are dropped; the console shell's cached running list is bumped inside the write, which is only an invalidation.
- An illegal move (or `:conclude` before the event's end, D-EVT-17) is a 422 on `state`.
