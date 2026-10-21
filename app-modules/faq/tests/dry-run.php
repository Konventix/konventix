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
        // Old Eventula links, kept alive on purpose (#461).
        'faq.legacy' => 'answers 301 by design',
        'faq.legacy.category' => 'answers 301 by design',
    ],
    'gated' => [
        // FAQ is gateable too and seeded for the LAN only (`DemoFaqSeeder`):
        // the fair's public help page is the gate's 404 (#461).
        'faq.' => 'module:faq',
    ],
];
