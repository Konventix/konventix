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
        // A permanent redirect from the retired Content comment queue to the
        // console's one moderation queue (ADR-0076); it answers 302 by design.
        'admin.content.comments.index' => 'redirect to the moderation queue',
    ],
];
