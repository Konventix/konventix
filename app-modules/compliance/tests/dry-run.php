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
        // `konventix:seed` never posts to the public data-request form, so no
        // `DataSubjectRequestVerification` row — and therefore no valid token
        // — exists for this route's `{token}` to point at (ADR-0050 §4).
        // PublicDataRequestTest mints one.
        'data-requests.public.verify' => 'needs a mailed verification token',
        // The token only exists once
        // `NotifySubjectOfRequestOutcome::handleExportCompleted` mails an
        // account-less subject an archive link (ADR-0050 §9), which
        // `konventix:seed` never triggers — no export request is ever
        // fulfilled for a seeded person, so no `archive_token_hash` exists
        // for this route's `{token}` to point at. `AccountLessArchiveTest`
        // mints one directly.
        'data-requests.public.download' => 'needs a mailed archive token',
    ],
];
