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
        // Steam's OpenID round trip: redirecting away, and coming back with a
        // signature this test cannot mint (D-IDN-01).
        'social.redirect' => 'hands off to Steam',
        'social.callback' => 'requires a signed Steam response',
        'social.complete' => 'requires a pending social signup in session',
        // Console sign-in through the operator's OIDC provider (#534): the
        // console host only, so a brand host answers 404 by design.
        'console-oidc.redirect' => 'hands off to the operator\'s identity provider; console host only (#534)',
        'console-oidc.callback' => 'requires a signed OIDC response; console host only (#534)',
    ],
];
