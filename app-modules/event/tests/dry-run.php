<?php

declare(strict_types=1);

/*
| What tests/Feature/DryRunTest.php needs to know about this module's routes
| (keys: `skipped`, `gated`, `redirectAllowed`, `redirectTargets`; each may be
| left out). See app-modules/resources/tests/dry-run.php for the format.
*/
return [
    'skipped' => [
        // The LAN Party Publishing Standard document (D-PUB-01, #757): JSON for
        // LAN directories, 404 until a brand switches LPPS on, never a screen;
        // covered by LanPartyDocumentTest and LanPartyEndpointTest.
        'event.lpps' => 'JSON document for LAN directories, not a screen; covered by LanPartyEndpointTest',
    ],
];
