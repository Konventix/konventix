<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Slices;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;

/**
 * Slice 6 of the showcase (wave 2): **Messaging**, **Support**,
 * **Compliance** and **Identity**. Runs last in every phase, so it sees
 * what the others did.
 *
 * What STORY.md expects from it:
 *
 * - Messaging: the brand's mail settings on the application mailer, a
 *   template override, suppressions, a delivery log with every status,
 *   inbox notices.
 * - Compliance: brand policies with versions and consents, data requests in
 *   different states (showcase accounts only). The concluded edition's
 *   retention clock starts by itself on `EventConcluded`; retention rules
 *   must not purge the archived edition's history overnight.
 * - Support: requests in every state and category, filed on the demo brand
 *   by showcase accounts (Anna among them), internal and external replies,
 *   a known issue; at Demo-LAN Live requests from the event (check-in
 *   trouble, a seat problem).
 * - Identity: one locked showcase account, a merge candidate pair.
 * - Not seeded (operator-level, D-DEMO-06): API tokens, support escalation
 *   stages and groups, login providers, operator mail and bounce settings.
 *
 * Support's model is operator-wide (not `BelongsToBrand`): file every
 * request with the demo brand's id and a showcase account.
 * `support:purge-requests` deletes closed requests 180 days after
 * `closed_at`, so never backdate a closure that far.
 */
final class ShowcaseOperationsSlice implements ShowcaseSlice
{
    public function setUp(ShowcaseContext $context): void {}

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

    public function finish(ShowcaseContext $context): void {}
}
