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
 *   `$context->as('<module>')` (the system actor `<module>:showcase-seed`).
 * - No factory and no Faker, not even where no Action exists: the
 *   production image ships without `require-dev` (ADR-0049 §1), staging is
 *   seeded from it, and a `::factory()` or `fake()` call fails there
 *   part-way through a run. Where no Action exists, write the model the way
 *   the module would (`new Model([...])->save()`), and say so in a comment.
 *   `tests/Unit/ArchitectureTest.php` refuses a factory, `Factory::new()`,
 *   `fake()` or `Faker\` anywhere under `Showcase/`.
 * - The older demo seeders may be reused only through methods that reach
 *   no factory either. The same test follows every call the showcase makes
 *   into them, through their own methods and the demo seeders they are built
 *   with. Factory-free today (2026-10-25), most of them shaped for the
 *   archetype brands, so read one before reusing it:
 *   `DemoUserSeeder::enrol()`, `::pendingCount()`; `DemoMediaSeeder::handle()`;
 *   `DemoAdmissionSeeder::seedSigningKey()`;
 *   `DemoCommerceSeeder::seedBookkeepingSettings()`, `::seedShop()`;
 *   `DemoResourcesSeeder::seedPlan()`, `::seedPickupPoint()`,
 *   `::seedClanRow()`, `::seedNamedClanSeat()`, `::seedFloorPlanBookings()`,
 *   `::seedSeatClaims()`; `DemoPlatformSeeder::seedRoles()`,
 *   `::retroNineties()`; `DemoEventSeeder::handle()`; `DemoFaqSeeder::handle()`;
 *   `DemoGallerySeeder::handle()`; `DemoGameOpsSeeder::handle()`;
 *   `DemoSponsoringSeeder::handle()`, `::selectFor()`, `::selectForCompetitions()`.
 *   Never `DemoPlatformSeeder::seedFooter()`, `::seedThemeCatalogue()` or
 *   `::seedFavorites()`: they are factory-free but operator-wide (D-DEMO-06),
 *   and the test refuses them too. Factory-bound, so unusable:
 *   `DemoUserSeeder::handle()`, `DemoRegistrationSeeder::handle()`,
 *   `DemoCommerceSeeder::handle()`, `::seedSettlementAccounts()`,
 *   `::seedPickupOrder()`, `DemoAdmissionSeeder::handle()`,
 *   `DemoCompetitionSeeder::handle()`, `DemoComplianceSeeder::handle()`,
 *   `DemoContentSeeder::handle()`, `DemoMessagingSeeder::handle()`,
 *   `DemoResourcesSeeder::seedCatalogue()`, `DemoStaffingSeeder::handle()`,
 *   `DemoStaticPageSeeder::handle()`, `DemoRushSeeder::handle()`.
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
