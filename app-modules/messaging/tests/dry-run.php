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
        // The demo seed sends no mail at all — konventix:seed never calls
        // SendMessage — so no MessageRecord exists for this route's
        // `{message}` parameter to point at. `admin.messages.index` still
        // walks; only the detail screen needs a row.
        'admin.messages.show' => 'no message record after seeding — konventix:seed sends no mail',
        // #649 AP3: reached only through the signed link of a notice mail, and
        // the demo seed raises no notice to mail one for. Without a signature
        // the route answers 403 before the screen this walk checks.
        // `NoticeAcknowledgeTest` mints a link and walks both sides of it.
        'messaging.notices.acknowledge.show' => 'needs a signed notice acknowledgement link',
    ],
    'redirectAllowed' => [
        // The template editor's edit screen needs a brand picked in the
        // console shell (`ConsoleSelection`, ADR-0029); see Commerce's
        // coupon editor for the same guard. A plain `<400` still proves it is
        // wired up and reachable.
        'admin.messages.templates.edit',
    ],
];
