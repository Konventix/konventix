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
        // The entrance device API (ADR-0033) authenticates with a device
        // token, not a session, and returns a delta feed rather than a page.
        'entrance.delta' => 'device-token API',
        'entrance.signing-keys' => 'device-token API',
        'entrance.search' => 'device-token API',
        // The label station API (#655) authenticates with a station token too.
        'label-station.ping' => 'station-token API',
        'label-station.jobs' => 'station-token API',
        'label-station.jobs.label' => 'station-token API',
        'label-station.jobs.document' => 'station-token API',
        // The A6 badge routes (#759) answer a PDF and write the badge ledger
        // as they do; they need an uploaded PDF and a rule that gives the
        // route, which the demo seed does not set up. Their own tests do.
        'admin.admissions.a6' => 'prints a ticket and writes the badge ledger; needs an uploaded A6 PDF',
        'admin.events.attendees.a6' => 'prints a batch and writes the badge ledger; needs an uploaded A6 PDF',
        'admission.tickets.badge-pdf' => 'downloads the A6 badge; needs an uploaded PDF and the download route',
        // Reached from an emailed link and nowhere else: it carries a
        // one-time credential in the URL that seeded data cannot produce.
        // Its own test mints one.
        'admission.claim.show' => 'needs a signed claim link (#292 §4.3); the same URL the POST takes',
    ],
    'redirectTargets' => [
        // Console routes that are a dispatcher, not a screen: they redirect to
        // the first tab the user may open, so the walk asserts the redirect
        // target instead of a 200. The tabs themselves are walked as ordinary
        // screens. `EntranceConsoleController::index` (#328) sends the operator
        // admin, who holds every capability, to the check-in tab.
        'admin.events.entrance.index' => 'admin.events.entrance.check-in',
    ],
];
