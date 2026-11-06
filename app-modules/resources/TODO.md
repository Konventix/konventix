# Resources — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

- [ ] **Row tickets, 0.35.0** (decision log Round 12, ADR-0090, design
      `docs/superpowers/specs/2026-10-22-row-tickets-design.md`). Planned:
  - [x] #610 Rows in the plan: `seatRows` / `seatRowId` in the document,
        "Form row", label, groups-only, `resource_seat_rows` and
        `resources.seat_row_id`/`seat_row_position`, invariants (server and
        `invariants.ts`), warnings, the `row_booked` conflict without
        `release`, the row claim columns on `resource_claims` (design §4).
        Follow-ups it found:
    - [x] The organiser's plan view (read-only, F3b) and the embedded plan do
          not draw row outlines yet; `PlanRowOutlines.vue` already takes the
          view's orientation, so the display slice (#615) only mounts it.
          Done in #615: `PlanViewScene` outlines the booked rows.
    - [x] The registrant's picker (`SeatPickerReader`) still gets the whole
          document, `seatRows` and `seatRowId` included. Decided in #613: it
          keeps them — the per-ticket picker and "Change row" draw the rows,
          and a row label is what the buyer is meant to see.
    - [x] The demo plan is still an empty "awaiting layout" hall, so the demo
          data has no row; the slice that adds a demo row ticket (design §13)
          gives that plan places and a row at the same time. Done in #612:
          the LAN plan gets "Reihe 1" (eight seats, groups only) and the
          "Clan row" ticket takes it.
    - [x] `resource_claims.group_name` joins the claim's GDPR export and
          erasure with the slice that writes it (#615). Done in #615.
  - [x] #612 The checkout row hold: `Platform\Seating\RowSeating` bound by
        `Seating\ResourcesRowSeating`, `HoldRowForRegistration` (first fit,
        smallest fitting row, `SKIP LOCKED`, all-or-nothing in a savepoint,
        30-minute clock or none), `ConfirmRowClaim` (confirm, re-take, the
        quota through `SeatUnitLedger`, `confirmed_at`), the sweep expiring
        per claim, `FulfilResourceClaims` holding in id order, the row race in
        `resources:probe-seat-race --row`, `resource_row_holds_total`, the
        gauge `resource_row_claims_without_row` and
        `KonventixRowTicketWithoutRow`, the demo row ("Reihe 1") on the LAN
        plan (design §6, SPEC "As built"). Follow-ups it leaves:
    - [x] `PlaceClaimForOperator` and `AssignPlacesToRegistration` still treat
          an `unplaced` row claim like a single one (an organiser could place
          single seats for it): #613 refuses the re-pick and seats holders
          in the row only.
    - [x] A confirmed row ticket without a row has no action of its own on
          the unplaced page yet; it is listed first, and the organiser's move
          (`MoveRowClaim`) is #613's. Done: "Move row" on its line.
    - [x] The design's §10 trailing `seatRowId`/`seatRowLabel` on the
          booking events are not added here (#615 needs them for display).
          Done in #615.
  - [x] #613 Seats inside the row: holder-only pick in the row, unbind
        instead of release (`UnbindRowSeat`), the paths that must not unseat
        a row (re-pick and CLI refused, reseat inside the row, release and
        revocation unbind, the organiser's placement in row mode), singles out
        of groups-only and booked rows, `MoveRowClaim` with position mapping
        and `SeatUnitLedger`, `SwapRowSeats`, `resources.row-seat-unpicked`,
        `resource_row_moves_total`, the Row tickets tab with move, swap and
        the group name field (#615's `SetRowGroupName`), the buyer's row card
        and "Change row" (design §7, SPEC "As built").
  - [x] #614 `resources:remind-row-seats` (D-7 and D-1, 09:00 event time),
        `resources.row-seat-reminder` / `row-seat-unpicked`, the unpicked
        holders list and attention count, the pending list (approval, unpaid
        transfer, unpaid door payment) linking to Commerce's hand-cancellation
        lists (design §8). Done (SPEC "As built (#614)"): the sweep with its
        receipts (`resource_row_reminders`), the clock on the window's new
        `timezone`/`cancelled_at`, the claim projection (`awaiting`,
        `awaiting_since`, `settlement_due_on`, fed by Registration's events and
        the new `dueOn`), two tabs on the seat assignment page, the attention
        count, three gauges and the sale dashboard's panels, GDPR and merge.
    - [x] `MoveRowClaim` (#613) sends `resources.row-seat-unpicked` through
          `RowSeatMails::sendUnpicked()` to each holder left without a
          counterpart seat; the template and its payload are registered here.
          Done in #613 (`NotifyHoldersOnRowClaimMoved`).
    - [ ] The pending list does not see an approved registration whose online
          payment is still to come (the order sweeps end it by themselves), an
          approved invoice type waiting for its payment, or a payer who switched
          provider after the first announcement (the event is emitted once).
    - [ ] The demo has one confirmed row ticket (its four tickets fill the
          "without a seat" tab) but nothing waiting for an approval or a
          payment; a second demo row and an application type would fill the
          other tab.
  - [x] #615 Display: row places `blocked` with `rowBlocks` on the public
        plan, hover texts ("Blocked by row ticket", the group name and the
        handle only under the event's seat-names switch), no name on an
        unbound row seat, the console's row fields and hover, the picker's
        "reserved for a row ticket / for groups", `MySeatplanData::$rowPlaceIds`,
        `SetRowGroupName` (buyer field on "Meine Registrierung", organiser
        field in the plan view's details), `seatRowId`/`seatRowLabel` on the
        booking events and Admission's "Reihe 3, Platz 4" (design §9, SPEC
        "As built"). Follow-ups it leaves:
    - [x] The Row tickets tab (#613) is the organiser's place to see every
          group name at once; until it lands the plan view's details are the
          only organiser field for `PUT admin/seating/claims/{claim}/group-name`.
          Done in #613: the tab edits and clears it through that endpoint.
    - [ ] A shared word filter for the chat and the group names (decision log
          D-RES-14: later, not 0.35.0).
    - [ ] The public plan's picked-seat handles on a row show only at the
          event's switch; a row's label is deliberately not public. If
          operators want it, it is a new decision, not a flag here.

- [x] **The seats of a closed event are locked for self-service, 0.35.1**
      (#622, decision log Round 13 D-RES-15, ADR-0092). Done (SPEC "A closed
      event's seats are locked for self-service"): `concluded_at` on the window
      (`ProjectEventWindow::handleConcluded`, the first value stays;
      `ResourceEventWindow::isClosed()` = concluded or archived or cancelled),
      the refusal `Support\ClosedEventSeats` in the buyer's and holder's Actions
      (`AssignPlacesToRegistration`, `AssignPlaceToAdmission`, `MoveRowClaim`,
      `SetRowGroupName`; `registrant` mode only), the read-only picker
      (`SeatPickerData::$eventClosed`, `SeatPickPanel`'s `readonly`), the row
      switch's refusal, the slots on "Meine Registrierung" and the ticket page,
      the viewer's own picker link on the public plan; organiser and system
      paths untouched (tested on a closed event). Follow-ups:
  - [ ] After the deploy run `event:replay-details --with-state` once
        (`docs/operations.md`); the migration already closes what the state
        says, the replay restates it from the contract.
  - [ ] The public seat plan of a *concluded* (not archived) event is still
        served and listed like an open one. That is deliberate (the plan is
        unchanged by D-RES-15); whether a concluded event should leave the
        listing is a separate decision.
  - [ ] `HoldRowForRegistration` and `ConfirmRowClaim` do not ask whether the
        event is closed: whether a closed event still sells is Registration's
        rule, not a seat change by a participant.

- [x] Stations as plan elements (#567, ADR-0086, D-RES-01): `ElementKind::Station`
      with `StationType` (checkin, infopoint, tournament_desk, coffee_bar,
      pickup) and `PlanElementData.stationType`/`active` — additive to
      `konventix.plan/v1`, name in `label`, heading in `rotation` (degrees
      clockwise from the top edge of the plan, 0 looking up), point shape,
      root or zone only; `PlanInvariants` and the editor's `invariants.ts`
      check name, type, shape and parent. `resource_stations` is projected by
      `SavePlan` through `Plans\StationProjector` (world position and heading,
      foreign ids refused) and follows `PublishPlan`/`UnpublishPlan`;
      `StationChanged` after the commit; `resources:replay-stations`;
      `EventStationsQuery`. Editor: station tool (`T`), `PlanInspectorStation`,
      `PlanStation.vue` through `PlanBackdrop`, `stations.ts` (vitest) for the
      heading maths. A station's icon and name stay upright under a turned
      view (`uprightFrame`, one counter-rotated group about the station's
      centre, the name on the screen side away from the arrow) and the arrow
      turns with the plan — pinned at one, two and three quarter turns in
      `PlanStation.test.ts`. `StationProjectionTest`, `StationDocumentTest`,
      `StationQueryTest`.
- [ ] Wave 2 on top of stations: the point of view (F3) reads the heading and
      the station list through `EventStationsQuery` (done in F3b, with a
      `StationData` for the props); Commerce (F5) keeps
      its pickup point from `StationChanged` and owns "one active pickup point
      per event" (D-COM-25) — Resources neither warns nor refuses a second
      pickup station, and a `PlanWarningCode` for it is the place to add that if
      Commerce wants it.
- [ ] Stations in the plan editor are placed at the root only and a rotated
      zone still moves a station dragged inside it wrongly (the same
      `absolutePosition` limitation as every other element, see the plan
      editor follow-ups below); the accessible list view of the picker lists
      places only, not stations.
- [x] The public seat plan block (F2b, #594, D-RES-07): `public-seatplan`,
      one published plan of one publicly listed event per block, read-only,
      registered by Resources (the "does not own" line in `SPEC.md` is
      corrected). `ViewerIndependent` + `ProvidesEditorContext` (the brand's
      published plans, each with whether its event is listed); the event's
      listing state is projected into `resource_event_windows`
      (`public_since`, `visibility`, `archived_at`, backfilled from `events`)
      by `ProjectEventWindow`. Two public `lean` answers — the plan's public
      subset (`PublicSeatplanDocument`: a whitelist by kind and by field,
      inactive stations out) and the occupancy `free|occupied|blocked` without
      identity (`ComputePlanAvailability::publicStates()` over the picker's
      three-second map) — cached as JSON strings in `seating:{event}`
      (`PublicSeatplanReader`), `Cache-Control: public` with an ETag and 304,
      invalidated by `InvalidatePublicSeatplan` and the listing events. The
      signed-in holder's own seat is `GET /my/seatplans/{event}/{plan}`
      (`MyEventSeatClaimsQuery`, `MyEventSeatTicketsQuery`,
      `MySeatplanReader`), a client fetch, so the block stays the same for
      everyone. Front end: `SeatPlanScene` `readonly` (no tap, page keeps its
      scrolling, a cross-hatch for "not available"), `PlanListView` without a
      claim as the accessible list, `PublicSeatplanLegend`, `usePublicSeatplan`
      (no polling, a Refresh button). `PublicSeatplanBlockTest`,
      `PublicSeatplanEndpointTest`, `MySeatplanEndpointTest`,
      `PublicSeatplanDocumentTest`, `EventWindowListingTest`; vitest for the
      block, the scene's readonly mode, the list view and the pure rules; the
      demo seeds `/pages/seating` for the LAN.
- [x] Names on the public seat plan (F2c, D-RES-08, ADR-0089): the event's
      switch (`resource_event_windows.seat_names_public` from Event's
      `EventSeatNamesPolicyChanged`) and the person's opt-in
      (`resource_seat_people`, `ProjectSeatPerson` from `UserProfileUpdated`,
      tombstoned by `PublicSeatNames::forget()` through the GDPR handler and
      `ForgetAnonymizedSeatPerson`) decide which places of the cached
      occupancy carry `names` (handle and a guest-openable profile link);
      `PublicSeatNames::forgetEventsOf()` bumps `seating:{event}` on every
      change, an account merge included. Front end: handles on the seats
      through `PlanSeatLabels`' new `words` mode (upright, fitted, never
      initials), in the place's tooltip and accessible name
      (`SeatPlanScene` `names`) and in the list (`PlanListView` `names`), a
      line saying names are on. `PublicSeatNamesTest` (22 cases: both switches,
      holder vs buyer, holds, orga reservations, links, toggles in both
      directions, rename, erasure by handler and by event, tombstone against
      replay, merge, brands, leaks, shared answer), vitest for the label
      fitting, the scene, the list, the block and the pure rules.
- [x] The seat card on the public seat plan (0.35.2, #624, D-RES-16 …
      D-RES-18, ADR-0093): a click, tap or Enter on a place — or a label in the
      list — opens a card with the label, category, state, the occupant's
      handle (both opt-ins), the row ticket with the booked row's label
      (`PublicRowBlockData::$rowLabel`, `Support\PublicRowLabels`) and the group
      name (under the switch), and the profile link. Popover from `sm` up,
      bottom sheet below, focus back to the place on Escape;
      `SeatPlanScene` `inspectable` (roving tab stop, arrow keys, focus ring),
      `PlanListView` `inspectable`. The viewer's own link comes from `GET
      /my/seatplans/{event}/{plan}/profile-links` (`PublicSeatProfileLinks`,
      throttled, answers only for handles the cached occupancy names).
      `PublicSeatProfileLinksTest`, `RowDisplayPublicTest`, vitest.
      Follow-ups: the endpoint has no metric (a read behind `auth` and a
      throttle); a card for the console's plan is not wanted (its own panel
      stays).
- [x] The list view of the public seat plan links handles per viewer (0.35.4,
      #627, D-RES-19): the block asks `profile-links` for the handles on the open
      list in chunks of 25 (`usePublicSeatplan.requestProfileLinks()`), the
      list shows the viewer's answer by the card's rule (`viewerSeatNames()`),
      a refresh asks again (for the open card's handle too), a guest asks
      nothing and a failure keeps the guest links. Vitest only; no server change.
- [ ] Follow-ups of the public seat plan: the demo seeds the event's switch on
      and, since 0.35.2, one opted-in occupant (the clan's buyer, who holds a
      ticket of the row ticket and picked its first seat,
      `DemoResourcesSeeder::seedNamedClanSeat()`), so `/pages/seating` shows the
      note, one handle and a seat card to open; the demo's drawn places are the
      clan row's eight (the 24 seats of the catalogue are seeded straight into
      `resources`, not drawn);
      names carry no team or status (the organiser's plan view has those);
      a switch per plan, should an organizer want names in one hall only;
      polling is deliberately absent (the page view is the freshness, "Refresh"
      asks again) — add it only with a load test, the shared map is three
      seconds fresh already; a block showing several floors as tabs is
      several blocks today; the console has no preview of the block.
- [x] Point-of-view orientation in the shared renderer (F3a, D-RES-02): an
      `Orientation { quarterTurns }` folded into `transform.ts`'s one world
      transform (`svg = R·(world − pan)·zoom + c`, `R⁻¹` in `svgToWorld`,
      `panFrom` and `pinch`), the viewBox swapped and the fit computed on the
      rotated extent for a quarter turn, `SeatPlanScene`'s optional
      `v-model:orientation` and `rotatable` props (the picker and the editor
      pass neither and render as before), upright labels and glyphs in
      `PlanBackdrop`/`PlanPlace` with moved anchors, and the turn buttons plus
      live region in `SceneZoomControls`. The organiser's plan view (F3b, below) is the first page to use it.
- [x] The organiser's plan view (F3b, #574, D-RES-02/03/04/06): the read-only
      page `admin/events/{event}/seating/plan` for `view-resources` (not only
      `manage-plans`) with live occupancy (15 s poll, paused in a background
      tab, last state kept with a note on a failed refresh), plan tabs, the
      scene's turn buttons, every active station as a viewpoint (heading →
      nearest quarter turn, ties 45° left of up, pan to the station at the
      current zoom) and saved views per plan (`resource_plan_views`, outside the
      plan document; save with `view-resources`, rename and delete by the author
      or `manage-plans`); the view in the URL and, per device, in `localStorage`
      behind `functionalCookiesAllowed()` (read in `onMounted`, cleared with the
      consent); the beamer/print page `…/seating/beamer` (Fullscreen API,
      large legend, print stylesheet, light theme, one landscape page); the
      place list and details as the keyboard path. New: `PlansViewQuery`,
      `PlanViewPresetsQuery`, `CreatePlanViewPreset` / `RenamePlanViewPreset` /
      `DeletePlanViewPreset`, `PlanViewController`, `StationData`,
      `PlanOrganiserViewData`; the scene's `v-model:view`, `showUnavailable`,
      `fill`, `ariaLabel`, `place`. Entry points: the "Plan view" navigation
      entry, the event desk's seats card. `PlanViewTest`, `PlanViewPresetTest`,
      vitest for `viewpoints`, `planViewParams`, `planViewMemory`,
      `usePlanViewState` and the scene.
- [x] The plan view where the organiser works (F3c, #593, D-RES-04): the
      seat assignment's plan above the table of `admin/seating/Unplaced.vue`
      (a tap on a free place → "Give this place to" → the existing
      `PlaceClaimDialog` with the place prefilled, `prefillPlace`), and Resources'
      `SeatLocatorPanel` in the `admission.entrance.check-in` and
      `competition.desk.check-in` slots (the guest's seat, the team's seats,
      "no seat" said). New: `EventPlanEmbed`, `EmbeddedPlanView`,
      `useEventPlanData`, `useSeatLocation`, `highlights.ts`, `PlaceAssignControl`;
      `PlanViewScene`'s `highlightedPlaceIds`, `usePlanViewState`'s `surface`
      (no URL, a device key of its own), `usePlanOccupancy`'s `poll`;
      `SeatLocationQuery`, `SeatLocationReader`, `SeatLocationController`,
      `BuildSeatLocatorSlot`, `SeatLocationData` & co., `plan-data` and `seats`
      routes; `Platform\Slots\ConsoleSlots` in Platform. `SeatLocationTest`,
      vitest for `highlights`, the scene's rings, `EmbeddedPlanView`,
      `SeatLocatorPanel`, `PlaceAssignControl`, `prefillPlace` and the surfaces
      of `usePlanViewState` and `planViewMemory`; the hosts' slot tests live in
      Admission and Competition.
- [x] Name, team and competition status on the seats (F3d, D-RES-05): "Show
      on seats" on the plan view, the beamer page and the embeddings
      (`PlanOverlaySelect`, `overlay` in `planViewParams`/`usePlanViewState`),
      the labels (`PlanSeatLabels`, `seatOverlays.ts`: upright under every
      turn, fitted to the seat, printed), the legend (`PlanOverlayLegend`), the
      list and the details in words; the occupancy's `competitionEntries`
      (`SeatCompetitionEntryData`, `SeatCompetitionStatus`) on the plan view's
      `view-resources` path only, from the read models `resource_competitions`
      and `resource_competition_entrants` (`ProjectCompetition`,
      `ProjectCompetitionEntrant`, keyed on the foreign id alone, rival insert
      absorbed, older facts dropped; `SeatCompetitionReader`), fed by
      Competition's lifecycle and entry events plus the new `EntrantUpdated`
      and `EntrantAnnounced` (Competition's SPEC); GDPR export and erasure and
      the account merge follow the rosters. `CompetitionProjectionTest`,
      `PlanViewOverlayTest`, vitest for `seatOverlays`, the labels, the select,
      the legend, the list, `planViewParams` and `usePlanViewState`.
- [ ] Follow-ups from F3d: "eliminated" is no status — Competition announces no
      knock-out per entry (its standings are its own), so the seat says
      "playing" until the competition finishes; a contract event per entry
      knocked out would be Competition's to add. The status overlay shows the
      first of a person's entries only (the details and the list name them
      all). A seat bound to no ticket names the registrant (the name's rule), so
      a "+1" seat shows the registrant's team. The overlay is not part of a saved
      view. Run `competition:announce-competitions` and
      `competition:announce-entrants` once after the deploy (operations.md).
- [ ] Follow-ups from F3c: the demo seed publishes no plan with places, so the
      seat assignment's plan, the desks' panels and the plan view page show
      "no seat plan" on a seeded instance (`DemoResourcesSeeder::seedPlan` is an
      empty draft by design); a ticket whose registration has unbound places
      *and* other tickets with bound ones is shown the unbound places (the list
      does the same) although they may belong to a sibling ticket; the seat
      assignment cannot yet pick several places before opening the dialog (one
      tap, one dialog — a group is seated place after place); the desk panels
      show the guest's place only, not the neighbours or the table's other
      occupants; `GET …/seating/seats` answers 40 tickets or people at most.
- [ ] Follow-ups from F3b: a merged-away account stays the author of its saved
      plan views (`MoveResourcesDataOnAccountsMerged` leaves `created_by`, like a
      plan's), so only `manage-plans` changes them afterwards — move them with the
      account if that turns out to matter; the plan list has no "open in plan view"
      row action (it needs the event id on `PlanRowData`); the printed sheet is one
      fixed height of the plan, a bigger paper (A3) is not used better than A4;
      a saved view of a plan whose size changes later keeps its pan and zoom in
      millimetres of the old page; the plan view's `localStorage` key is not in the
      cookie declarations (cookies only) — declare it if the register should list
      storage keys.

- [x] Seat claims shrink with a reduced registration (round 4, Task 23,
      D-REG-15): `Actions\ReduceSeatClaim` +
      `ReduceSeatClaimOnRegistrationQuantityReduced` (ungated, like the
      release listeners beside it) — `resource_claims.quantity` minus the
      `seating` grants' own quantity, surplus occupying bookings released
      through `ReleaseResourceBooking` with reason
      `registration_quantity_reduced`, unattended first and newest first,
      never the whole claim. Idempotent per
      `resource_claim_reduction_receipts.(claim_id, reduction_id)`.

- [x] A seat per ticket (#292 §6): `resource_admissions` read model off
      Admission's events (`ProjectAdmission`, backfilled by
      `admission:announce-ownership`), `resource_bookings.admission_id`
      with the partial unique index `resource_bookings_one_place_per_admission`,
      `AssignPlaceToAdmission`, the per-admission picker routes and
      `AdmissionSeatController`, `Pick.vue`'s per-ticket mode (`maxPlaces`),
      per-ticket rows in `SeatSummarySlot`, and `TicketSeatSlot` on the
      ticket page.
- [x] Seat picker usable by mouse, swap on click, list behind an
      Accessibility toggle, hover labels (2026-09-21 bugfix round, Task 1):
      `useScenePointer` reports an undragged primary `pointerup` as a world
      point and the scene resolves it with the pure `hitTestPlaces`
      (nearest centre within the 44 px radius, or inside a large place's
      box) — the per-place `@click` never fired under the svg's pointer
      capture, and the enlarged invisible hit circles let the last-painted
      seat swallow a dense row's taps. A free place at the cap is the
      `swap` reason (`selectWithSwap`: oldest out, quantity 1 replaces);
      `limit-reached` and `toggleSelection` are gone. The list of places as
      buttons is off by default behind `SeatPickPanel.vue`'s
      `aria-pressed` "Accessibility" button before the scene in DOM order,
      focus moving into the list when revealed. Per-seat `<text>` replaced
      by a `<title>` tooltip and `aria-label` per place `<g>`; groups and
      fixtures get labels in `PlanBackdrop.vue` above the
      `CONTAINER_LABEL_MM` threshold. `Pick.vue` split into
      `SeatPickPanel`, `SeatPickForm` and `useAvailabilityPoll`;
      `SceneZoomControls` out of the scene. Swap guarded in
      `SeatPickPageTest` and `AdmissionSeatControllerTest`.
- [ ] Follow-ups from that round: `PlanBackdrop`'s group and fixture
      labels sit on the unrotated bbox (`geometry.ts` docblock), so a
      rotated row's name lands beside, not above, it (still open after F3a:
      the view orientation moves the anchor along the unrotated box, the
      element's own rotation is a separate fix in `shapeBbox`, which would
      change today's output for rotated groups); the editor's
      `PlanCanvas.vue` still gets a `toggle` emit from the scene on a tap
      with the pan tool (harmless, unbound) — a `claim`-less scene could
      skip the hit test entirely.
- [ ] Extract the eligibility query and race handling shared by
      `AssignPlacesToRegistration` and `AssignPlaceToAdmission` into a
      concern (#292 follow-up; the plan asked for it, the two copies are
      fifteen lines each).
- [ ] A seating grant on a type without an admission grant keeps the
      registration-level picker; forbid or explain it in the type editor
      (#292 §12 point 2).

- [x] Category-quota ceiling, the supply half (design §12b, #282): a new
      `PlaceSupplyChanged` event (`src/Events/`) fires from `SavePlan`'s
      projection (blocked/unblocked) and `ReservePlaceForOperator`/
      `ReleaseOperatorReservation` (reserved/released) — the only places
      that already change a place's bookability outside a sale.
      `PublishPlan`/`UnpublishPlan` were wired into this too and then taken
      back out (#282 correction, §13 of the design doc): each snapshots
      the plan's current unblocked count at one instant, and the two
      snapshots need not match, so treating either as a supply move could
      zero out sales already recorded on the plain "draft, size the quota,
      sell, then publish" sequence. Carries the brand, the event, the
      category, a reason kept for observability only, and
      `direction`/`places` for how many units moved which way. Registration
      listens and consumes/releases the linked quota's unit; see its own
      TODO. Deferred out of this slice at the time, both since done: the
      `event` label on `resource_seat_claims_unplaced` (2026-09-10 batch
      amendment, `ResourcesGauges`), and the picker's and "Meine
      Registrierung"'s explicit "category full" state — `categoryNames` on
      `SeatClaimData`/`SeatSummaryData`, `categoryFullTitle()` and the
      named-categories `noFreePlacesMessage()` in place of the generic
      sentence (#282, 2026-09-24, this task).
- [ ] Hand-over from the seating build (#80): the human check on two phones
      picking the same place at the same time, and the `resources:probe-seat-race`
      child-process probe if it was not written in S3.
- [x] Phase 3: admin reseat (#279). `TransferResourceBooking` moves a seat
      (old booking released with reason `reseated`, new one firm in the same
      transaction), `PlaceClaimForOperator` seats an unplaced claim and
      `ReleaseSeatForOperator` gives a seat up (reason
      `operator_released_seat`), all behind `BookOnBehalf` and audited. The
      console has a seat card on the registration page and the page "Ohne
      Sitzplatz"; "Meine Registrierung" shows when the orga changed the seat
      (`resource_claims.operator_changed_at`, cleared by the registrant's own
      pick). The `assign_manual` resolution in the plan editor's conflict
      dialog is not part of it.
- [x] `EventRescheduled` also *shifts* the event's occupying whole-event
      bookings from the old to the new window (`ShiftEventBookings`, #28).
- [ ] Soft edit lock and deadline lock for the plan editor; audited override
      (#104). v1 has the version check plus conflict refusal only.
- [ ] Platform CMS block type embedding a published plan on a brand page
      (the viewer exists; the block registration does not).
- [ ] Plan editor follow-ups (S7 shipped the MVP): drag ignores a rotated
      parent's rotation (`absolutePosition` sums offsets only); raster
      backgrounds through `MediaPicker` are not wired on the edit page;
      a zone's shape is not auto-fitted to its children; per-category
      `default_shape` is not applied when a place is created (800 × 800
      always); the marquee selects by axis-aligned bbox only.
- [ ] Multi-claim picker (found in the 2026-09-10 fix wave's whole-branch
      review, #278): `Queries\MySeatClaimQuery` (the
      successor of the deleted `FindSeatClaimForRegistrant`) and the
      `registration.mine.show` slot both take the registration's newest
      non-released claim. An amendment deliberately creates a second claim
      (design §7.5 "Amendment adds a seating grant"), so a registration
      with two has the earlier one silently unreachable — no picker page,
      no summary row, nothing to show it was ever placed or ever will be.
      Needs a page (and a slot) that lists every open claim of a
      registration, not only the latest.
- [ ] Split the plan editor's three components still over the project's
      ~300-line guideline (CLAUDE_extra.md "Keep Vue pages small; extract
      components before a page passes ~300 lines"), found in the same
      2026-09-10 fix-wave review (#278) that also found this entry
      missing: `PlanCanvas.vue` (~351 lines), `PlanInspector.vue`
      (~378) and `PlanInspectorKindFields.vue` (~401). Left oversized to
      ship the S7 editor MVP; a review ruling parked the split here rather
      than blocking the slice on it, but the entry itself was never
      written until now.

- [ ] The picker's event link (Task 17b) is not gated on landing-page
      visibility the way Event's own hero and countdown blocks are
      (`isVisibleOnLanding()`): Resources projects name and slug from
      `EventCreated`/`EventRenamed` and hears nothing about publication
      state. A confirmed registrant's event is practically always visible,
      so this stays a note until Event emits a visibility change worth
      projecting.

## Backlog

Tracked in the "Nach Event" issue (design 2026-09-10 §14): floors and
templates, plan copy between events with category mapping, slotted
availability, re-pick notification and deadlines, `assign_auto` strategies,
group booking and neighbour use, export profiles (print PDF, PNG, safety,
infra), DXF and SVG backgrounds, georeference, utility nodes and cables,
corridor and power validation, JSON-Patch and API import, occupancy names on
the plan (SET-F-009), a CMS block, a Redis document cache, viewport culling,
arc shapes and layouts, plans above 2,000 elements, `EventArchived` and
`AdmissionRevoked` handling, per-admission seat binding (#16), German UI
strings (#132), automated accessibility tests (#183), a Plausible funnel
event (#90).

## Done

- [x] An ended event's page shows its published seat plans (`event.landing.after`,
      `EventSeatplansSection`), and the block speaks of taken rather than free places
      once the event has ended.

- [x] #357: seat claims and seat pick for a registration awaiting a deferred settlement (ADR-0071 point 4).

- [x] A seat change stays on the picker (#317): `SeatPickController::store()`
      and `AdmissionSeatController::store()` redirect back onto their own
      picker instead of the registration or ticket page, toast unchanged.
      The form keeps the page mounted (Inertia's non-GET `preserveState`)
      and scrolled (`:options="{ preserveScroll: true }"` on `SeatPickForm`'s
      `<Form>` — the first cut's `preserve-scroll` attribute is not a `<Form>`
      prop in Inertia 3 and did nothing, so the page jumped to the top, fixed
      in batch fix round 1); `Pick.vue` takes the fresh `currentPlaceIds` and
      availability over from the new props, so the new place shows as
      `mine` and the old one free without waiting for the poll. Giving a
      seat up (`destroy()`) is started from the ticket page and still
      returns there.

- [x] The seat picker names and links its event (bugfix round 2026-09-21,
      Task 17b): `SeatClaimData.eventName`/`eventSlug` from
      `ResourceEventWindow` (Resources' own projection, ADR-0004), both
      controllers pass the window, `seating/Pick.vue`'s heading links the
      name to the landing page when a slug is known. `SeatPickPageTest`,
      `AdmissionSeatControllerTest`.
- [x] Seating (#80, S0–S6, 2026-09-10). S0 refactors: per-booking idempotency
      and `n` unit bookings in `FulfilResourceClaims`, unit-mode quantity guard,
      cancellation and rejection listeners (ungated, ADR-0060), amendment
      listener, `resources:expire-holds` with its heartbeat, timezone-aware
      event windows with name and slug, event payloads with `eventId`,
      `resourceTypeId`, `registrationId`, `claimId`, `label`, `ref`. S1 schema:
      `resource_plans`, `resource_plan_versions`, `resource_claims`, the
      extended `resource_types`, `resources` and `resource_bookings`,
      `PlanDocumentData` and its cast, `ManagePlans`, default roles, ADR-0060.
      S2 save pipeline: `SavePlan`, `ValidatePlan`, invariants, diff,
      conflicts, warnings, versions, import and export, the example document.
      S3 claims and picking: `SeatClaimCreated`, `AssignPlacesToRegistration`
      (hold plus confirm in one transaction, the exclusion constraint decides
      races), operator reservations, `resources:assign-place`. S4 console:
      categories, plans, occupancy, reservations. S5 picker: `Pick.vue`,
      `SeatPlanScene`, the list view, availability polling, the
      "Meine Registrierung" slot, the type-editor slot. S6: metrics
      (`ResourcesMetrics`, `ResourcesGauges`, booking and plan recorders),
      the Seating dashboard row, `KonventixResourceHoldSweepStale`,
      `ResourcesGdprHandler`, this SPEC merged with the design.
- [x] S7 editor backend (#278): `PlanEditorData`, `edit`/`update`/`validate`
      on `PlanAdminController` (409 stale, 422 conflicts mirrored under
      `errors.conflicts`, 200 `PlanSaveResultData`), the three routes. Both
      endpoints delegate to `SavePlan`/`ValidatePlan`; nothing is
      reimplemented. `Edit.vue` itself is a later task — the render test in
      `PlanAdminTest` stays red until it exists.
- [x] S7 editor pure modules (#278): `ulid.ts` (client-minted Crockford
      ULIDs), `snap.ts` (grid snapping), `document.ts` (tree helpers over
      the generated Data types), `invariants.ts` (client mirror of
      `PlanInvariants::check()`, same keys as the server's 422),
      `generator.ts` (linear/grid group generation and regeneration from a
      label schema), and `usePlanStore.ts` (the editor's working copy:
      `applyMutation` with same-label coalescing inside 500 ms, a 50-step
      undo ring, dirty tracking against the last *sent* snapshot). All pure
      — no Vue except the store, no DOM — and unit-tested directly.
- [x] Plan editor MVP (S7, #80): `admin/plans/{plan}/edit` with tree,
      SVG canvas overlay (select, marquee, snapped drag, delete; V/S/L/D/
      Space/Esc/Del/Ctrl+Z/Shift+Ctrl+Z/Ctrl+S), inspector with
      kind-specific fields, category select, blocked/locked flags, group
      layout with regeneration and operator reservations, client
      invariants mirroring `PlanInvariants`, four-state save pill, and the
      conflict dialog that resends with `release` resolutions and the same
      expected version. Store: one `applyMutation` entry, 500 ms same-label
      coalescing, 50-step undo ring, `isDirty` against the sent snapshot,
      ADR-0038 guard.
- [x] Slice 8 (domain) — bookings, capacity modes and claim fulfilment.
      `resource_types` / `resources` / `resource_bookings` with ADR-0020's
      half-open `[starts_at, ends_at)` invariant as a **PostgreSQL exclusion
      constraint**, partial over `state IN (held, confirmed) AND is_exclusive`;
      `btree_gist` is the first `CREATE EXTENSION` in the repo. Hold → confirm
      → release Actions emitting `ResourceBookingHeld` / `Confirmed` /
      `Released`. `resource_claim` grants materialized; fulfilment fails soft.
      `ResourceEventWindow` projected from Event's events (ADR-0004).
- [x] Capabilities shipped as five cases in slice 8, `ManagePlans` as the
      sixth in S1; "manage availability" and "book own" are not cases.
- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
