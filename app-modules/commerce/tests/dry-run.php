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
        // The signature is half of the authorization (the other half is the
        // payer, `MyInvoicesQuery`), minted during a render that established
        // ownership (see MyInvoiceDocumentController). A URL built from route
        // parameters alone cannot carry one. `RegistrationSettlementSlotTest`
        // follows a real minted link.
        'commerce.my.invoice.document' => 'needs a signed download link',
        // Same reason as above (see MyCreditNoteDocumentController).
        'commerce.my.credit-note.document' => 'needs a signed download link',
        // `konventix:seed` never issues a refund, so neither archetype has a
        // credit note for this route's `{creditNote}` parameter to point
        // at — a genuine seed gap (ADR-0048 point 2), not a route that
        // cannot be a screen.
        'admin.credit-notes.document' => 'no credit note in seeded data — konventix:seed does not exercise a refund',
        // The order-addressed pay page (GitLab #5) authorizes on the order's
        // own buyer and 404s for anyone else — unlike `commerce.pay.show`,
        // where knowing the registration ULID is the authorization. The walk
        // signs in as one member chosen for their registration and their data
        // request, and konventix:seed leaves that person owning no order, so
        // there is no URL this walk could build that the controller would
        // serve. A genuine seed gap, not a route that cannot be a screen —
        // `OrderRepayPageTest` walks the page itself, both arms of the
        // ownership check included.
        'commerce.pay.order.show' => 'no order owned by the walking member after seeding',
        // Step two of the same pair (ADR-0066 §6.3, D-CPL-07) — the
        // confirmation pane behind `/pay/order/{order}`. Same seed gap and
        // the same ownership check: there is no order this walk's member
        // owns, so there is no URL the controller would serve.
        // `CheckoutContractConsentGateTest` walks both steps.
        'commerce.pay.order.confirm' => 'no order owned by the walking member after seeding',
    ],
    'gated' => [
        // The holding page (Task 13) sits behind its own feature, off for
        // both seeded archetypes — walking it here would only prove the
        // 404 `EnsureFeatureIsActive` already gives, not a working page.
        'commerce.waiting-room.' => 'commerce:waiting-room',
    ],
    'redirectAllowed' => [
        // The coupon editor's create screen needs a brand picked in the
        // console shell (`ConsoleSelection`, ADR-0029): the walk logs in and
        // hits routes directly, never visiting `ConsoleSelectionController`
        // to make a pick, so the session carries no selection and the
        // controller redirects to the index with a toast rather than
        // rendering. That is the screen's own guard working, not a broken
        // route — a plain `<400` still proves it is wired up and reachable.
        'admin.coupons.create',
    ],
];
