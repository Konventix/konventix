<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The props of `seating/Pick` (design §7.4): the claim being placed, the
 * categories it may choose from, every published plan of the event with its
 * document, the availability snapshot, and the places the registration
 * holds right now.
 *
 * Deliberately carries no `noFreePlaces` flag (2026-09-10 review fix,
 * reversing the first draft of this batch): the picker already polls
 * `availability` every 15 s, so a "nothing free" boolean computed only at
 * render time would go stale the moment a held place lapsed or was
 * released while the person sat on the page — a same-page contradiction
 * between the banner and the plan it sits above. `Pick.vue` derives the
 * banner from the polled availability itself, through the pure
 * `categoriesHaveFreePlace()` (`components/plan/eligibility.ts`).
 * `SeatSummaryData.noFreePlaces` is the different case: "Meine
 * Registrierung" has no live poll to derive from, so it keeps the
 * server-computed answer from `HasFreePlaceForClaim`.
 *
 * A row ticket's ticket (ADR-0090, design §7.1) carries its row's label and
 * plan, so the page opens on the row, and `mayPick`: only the ticket's holder
 * picks in a row (D-RES-12), so the buyer opening another holder's ticket
 * reads why instead of a picker.
 *
 * `eventClosed` (D-RES-15, ADR-0092): the event is concluded, archived or
 * cancelled, so nobody picks or changes a seat here any more. The page shows
 * the plan read-only under an "event is over" note, with no way to save, and
 * the availability poll stops. The Action refuses a post all the same.
 */
#[TypeScript]
final class SeatPickerData extends Data
{
    /**
     * @param  list<CategoryData>  $categories
     * @param  list<PlanViewData>  $plans
     * @param  list<string>  $currentPlaceIds
     */
    public function __construct(
        public readonly string $registrationId,
        public readonly SeatClaimData $claim,

        /** @var list<CategoryData> */
        #[DataCollectionOf(CategoryData::class)]
        public readonly array $categories,

        /** @var list<PlanViewData> */
        #[DataCollectionOf(PlanViewData::class)]
        public readonly array $plans,

        public readonly PlanAvailabilityData $availability,

        /** @var list<string> */
        public readonly array $currentPlaceIds,

        /** The admission being seated (#292 §6.4), null for the registration-level picker. */
        public readonly ?string $admissionId = null,

        /** How many places this page may select: 1 per admission, the claim's quantity otherwise. */
        public readonly ?int $maxPlaces = null,

        /** A row ticket's row label (ADR-0090), null for a single ticket. */
        public readonly ?string $rowLabel = null,

        /** The plan the row lies on: the tab the page opens. */
        public readonly ?string $rowPlanId = null,

        /** Whether the viewer may pick on this page — false for a row ticket the viewer does not hold. */
        public readonly bool $mayPick = true,

        /** The event is closed (concluded, archived, cancelled): the plan is shown read-only (D-RES-15). */
        public readonly bool $eventClosed = false,
    ) {}
}
