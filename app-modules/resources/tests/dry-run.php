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

        // The public seat plan block's three JSON answers (D-RES-07), fetched
        // by the block after it has loaded, never navigated to. The block is
        // walked through the demo's `/pages/seating`; the answers (public
        // subset, no identity, caching, scoping, the viewer's own seats) are
        // PublicSeatplanEndpointTest and MySeatplanEndpointTest.
        'resources.public-seatplan.plan' => 'JSON answer of the public seat plan block, not a screen; covered by PublicSeatplanEndpointTest',
        'resources.public-seatplan.occupancy' => 'JSON answer of the public seat plan block, not a screen; covered by PublicSeatplanEndpointTest',
        'resources.public-seatplan.mine' => 'JSON answer of the public seat plan block, not a screen; covered by MySeatplanEndpointTest',
    ],
];
