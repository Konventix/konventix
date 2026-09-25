<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * A payer confirmed the purchase terms for an order (GitLab #2): the cart
 * checkout and the registration checkout both emit this once the order it
 * authorises exists (the cart path: right after `PlaceOrderFromCart` placed
 * or reused it), and before the payer is sent to the provider.
 *
 * Commerce says only *that* a declaration was made, and by whom. Which legal
 * documents that covers, and which version of each was in force, is
 * Compliance's answer — it resolves the same texts the page put in front of
 * the payer and writes one Consent row per document. Commerce may not write
 * that row itself: modules talk through events only, and Compliance's models
 * and Actions are not reachable from here (ADR-0004, enforced by
 * tests/Unit/ArchitectureTest.php).
 *
 * `bindingContext` is the bag the confirmation step resolved its list from
 * (ADR-0066 §6.3, D-CPL-06): the union of the order lines' opaque
 * registration-side bags, plus the two facts Commerce owns — the provider
 * the payer chose in step one and the order id. Commerce never interprets a
 * key of it; Compliance is the only module that knows what any of them mean,
 * and it resolves *this* context rather than re-deriving a list from the
 * brand, which is what keeps the rows and the page the payer saw identical.
 *
 * Appended last with an empty default, so an existing named-argument
 * emission keeps working and an older queued payload replays as
 * "brand-wide", which is the behaviour it was recorded under.
 *
 * Payload is scalars/ULIDs only (ADR-0004) — never an Eloquent model.
 */
final readonly class CheckoutConsentGiven
{
    public function __construct(
        public string $brandId,
        public string $subjectId,
        /** Where the declaration was captured — `checkout` for both paths. */
        public string $captureContext,
        public string $acceptedAt,
        /** @var array<string, mixed> */
        public array $bindingContext = [],
        /**
         * The order this declaration authorised. Compliance writes one
         * consent row per order with it (#192). It is null only for a
         * payload queued before 0.10.5, which replays under the
         * per-version rule it was recorded under.
         */
        public ?string $orderId = null,
    ) {}
}
