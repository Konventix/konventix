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
        // A guest's own report is reached only through the 30-day signed link
        // in their receipt (#307, design §8.2), and `konventix:seed` files no
        // report to mail one for. Without a signature the route deliberately
        // answers the link-expired page rather than the screen this walk is
        // checking, which would pass while proving nothing. `GuestAccessTest`
        // mints a link for both sides of that.
        'support.requests.show' => 'needs a signed 30-day reporter link',
    ],
    'redirectAllowed' => [
        // The escalation's old settings page (#464) is a redirect to
        // Messaging's chains page with Support's notice type picked since
        // #649 AP4; the chains page is walked as a screen of its own.
        'admin.support.escalation.index',
    ],
];
