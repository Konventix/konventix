<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

/**
 * One module group's share of the showcase brand (wave 2 of 0.36.0). A slice
 * is resolved from the container once per run, so its constructor may
 * inject Actions and the existing `Demo*Seeder` helpers.
 *
 * The orchestrator ({@see ShowcaseSeeder}) calls, in this order:
 *
 * 1. `setUp()` of every slice, once per run, after the foundation exists
 *    (brand, modules, venues, personas, members, all seven events in their
 *    open states). Brand-wide things that hang off no single event.
 * 2. For each phase of {@see ShowcasePhase::slicePhases()} up to `Live`, for
 *    each event created in this run (oldest first), for each slice in
 *    registration order: `seed($phase, $event, $context)`, inside the
 *    brand ({@see ShowcaseContext::inBrand()}) and under the event's clock
 *    for the phase ({@see ShowcaseEvent::momentFor()}).
 * 3. `Close`: the orchestrator concludes, archives and cancels. No slice.
 * 4. `Aftermath`, like step 2.
 * 5. `finish()` of every slice, once per run.
 *
 * Rules every slice keeps:
 *
 * - Idempotent. `setUp()` and `finish()` run on every run, `seed()` only for
 *   events this run created; every write is guarded by "exists → skip",
 *   never an upsert over what an operator may have changed.
 * - Writes go through the production Actions, dispatched as
 *   `$context->as('<module>')` (the system actor `<module>:showcase-seed`);
 *   a factory only where no Action exists, said in a comment. The
 *   production image ships without Faker (ADR-0049 §1), and staging is
 *   seeded from it: a factory or `fake()` call fails there.
 * - Only the demo brand, the showcase accounts (`@demo.konventix.invalid`)
 *   and rows owned by them. Never another brand, never an operator-wide
 *   setting (D-DEMO-06).
 * - Cross-slice handoffs go through the database by the fixed names in
 *   STORY.md (a registration type "Sitzplatz", a competition "CS2 5v5"),
 *   not through values passed between slices.
 */
interface ShowcaseSlice
{
    /** Brand-wide seeding, once per run, before the first phase. */
    public function setUp(ShowcaseContext $context): void;

    /** One phase of one event created in this run. */
    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void;

    /** Brand-wide seeding, once per run, after `Aftermath`. */
    public function finish(ShowcaseContext $context): void;
}
