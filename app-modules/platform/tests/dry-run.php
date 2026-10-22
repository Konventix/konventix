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
        // Answers a reverse proxy asking whether to mint a certificate, and
        // deliberately lives outside the `web` group (ADR-0001).
        'platform.caddy-ask' => 'proxy endpoint, not a page',
        // Content-addressed files, not pages (ADR-0074): the URL needs the
        // row's current hash, and ThemeAssetDeliveryTest serves both.
        'platform.themes.stylesheet' => 'a theme stylesheet file, not a page',
        'platform.theme-fonts.file' => 'a theme font file, not a page',
        // A JSON read addressed by a `{module}/{type}/{id}` subject (ADR-0076):
        // the comment thread's "load more", not a page. The pages that host a
        // thread embed its first page and are walked as screens;
        // InteractionEndpointsTest pins the endpoint itself.
        'interactions.comments.index' => 'subject-addressed JSON endpoint, not a page',
    ],
];
