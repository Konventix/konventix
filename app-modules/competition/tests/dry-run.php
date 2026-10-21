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
        // A protected proof image, not a screen (#322): both answer a file
        // for a seeded-less media id, and a missing or unattached one is a 404
        // by design. ProofReadTest covers both.
        'competition.proofs.show' => 'file response, not a screen; covered by ProofReadTest',
        'admin.competitions.proofs.show' => 'file response, not a screen; covered by ProofReadTest',
        // The *Nächste Spiele* card's own refresh (competition design §10a)
        // uses the live hub's gate the same way: it answers only a member
        // admitted to the running event and 404s for anyone else. The
        // walking member is scanned in nowhere, so there is nothing to
        // serve. `HubCardsTest` walks it for an admitted viewer and for a
        // stranger.
        'competition.hub.next-games' => 'JSON refresh of the hub card for an admitted participant; 404s for anyone else by design',
        // The board's JSON refetch needs `?event=`; without it the answer is
        // a deliberate 404. `BoardConsoleTest` walks it with an event.
        'admin.competitions.board-data' => 'JSON refetch of one event\'s board; 404 without ?event= by design',
    ],
    'gated' => [
        // Competition is a gateable module (ADR-0003), and `konventix:seed`
        // switches it on for the LAN archetype only — a trade fair runs no
        // tournaments. Its participant pages 404 behind
        // `ensure-module:competition` for the fair, which is the gate
        // working; walking them there would only prove the 404
        // `EnsureModuleIsActive` already gives. The feature name is the one
        // `ModuleGate::featureName()` builds.
        'competition.' => 'module:competition',
    ],
];
