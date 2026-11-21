<?php

declare(strict_types=1);

/*
| What tests/Feature/DryRunTest.php needs to know about this module's routes
| (keys: `skipped`, `gated`, `redirectAllowed`, `redirectTargets`; each may be
| left out). The dry run walks the whole route table against the demo seed,
| so a route that is not a screen, or a module gate that is off for a seeded
| brand, is declared here, next to the module, instead of in the shared test.
*/
return [
    'skipped' => [
        // The seating console's dialogs fetch their candidate places as JSON
        // (#279); they need a claim or booking id the seed does not create.
        'admin.seating.claims.options' => 'JSON options of the place dialog for one unplaced claim, not a screen; covered by SeatAssignmentAdminTest',
        'admin.seating.bookings.options' => 'JSON options of the move dialog for one booking, not a screen; covered by SeatAssignmentAdminTest',
        'admin.seating.claims.row-targets' => 'JSON rows of the row ticket move dialog for one claim, not a screen; covered by RowTicketScreensTest',

        // The public seat plan block's four JSON answers (D-RES-07, D-RES-18),
        // fetched by the block after it has loaded, never navigated to. The
        // block is walked through the demo's `/pages/seating`; the answers
        // (public subset, no identity, caching, scoping, the viewer's own
        // seats, the seat card's profile links) are PublicSeatplanEndpointTest,
        // MySeatplanEndpointTest and PublicSeatProfileLinksTest.
        'resources.public-seatplan.plan' => 'JSON answer of the public seat plan block, not a screen; covered by PublicSeatplanEndpointTest',
        'resources.public-seatplan.occupancy' => 'JSON answer of the public seat plan block, not a screen; covered by PublicSeatplanEndpointTest',
        'resources.public-seatplan.mine' => 'JSON answer of the public seat plan block, not a screen; covered by MySeatplanEndpointTest',
        'resources.public-seatplan.profile-links' => 'JSON answer of the public seat plan block\'s seat card, not a screen; covered by PublicSeatProfileLinksTest',

        // The seat plan page a match page links to (#815): it needs an event
        // with a listed, published plan, which the walk's event resolver does
        // not pick; the page (plans, handles, 404s) and its link are
        // EventSeatplanPageTest.
        'resources.event-seatplan' => 'seat plan page behind a match page link, needs an event with a published plan; covered by EventSeatplanPageTest',
    ],
    'redirectAllowed' => [
        // The "Plan view" navigation entry (F3b): with an event selected in the
        // console shell (D-SEL-01) and a published plan on it, it goes straight
        // to that event's plan view; otherwise it renders the chooser of events
        // that have one. Which of the two the walk meets depends on the seed and
        // on the selection earlier requests left in the session, so the walk
        // asks for "reachable" (<400), not for a fixed 200 — a redirect target
        // cannot be asserted either, it carries the selected event's id. Both
        // arms are pinned in PlanViewTest, and the plan view the redirect leads
        // to is `admin.events.seating.plan`, walked as an ordinary screen.
        'admin.seating.plan',
    ],
];
