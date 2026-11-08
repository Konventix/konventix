<?php

declare(strict_types=1);

/*
| What tests/Feature/DryRunTest.php needs to know about this module's routes
| (keys: `skipped`, `gated`, `redirectAllowed`, `redirectTargets`).
*/
return [
    'skipped' => [
        // The server page's own refresh (#760): the same answer as the page,
        // as JSON. `EventServersPageTest` walks it for a holder and a stranger.
        'game-ops.event.servers.feed' => 'JSON refresh of the player server page; covered by EventServersPageTest',
    ],
    'gated' => [
        // GameOps is a gateable module (ADR-0003) the demo switches on for
        // the LAN archetype only; the player's server page 404s behind
        // `ensure-module:game-ops` for the trade fair.
        'game-ops.' => 'module:game-ops',
    ],
];
