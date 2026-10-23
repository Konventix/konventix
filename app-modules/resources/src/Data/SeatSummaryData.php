<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Models\ResourceClaim;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the registrant's own page shows about their seat (design §7.4,
 * amendment §13 of 2026-09-10): the claim's state, how many places it
 * allows, and the refs of the places it currently holds. No holder names,
 * no plan geometry — the picker is the place for that, and the component
 * links there by registration id through Wayfinder rather than carrying a
 * URL.
 *
 * `noFreePlaces`: backed by `HasFreePlaceForClaim`, the one call site left
 * once the picker started deriving its own "nothing free" banner live from
 * polled availability (see that Action's docblock) — never a bare "choose
 * your seat" link into a dead end.
 *
 * `seatingMode` (item 1 of the 2026-09-10 fix wave, #278): an `assign`
 * claim is not the registrant's to pick, so the slot shows the same
 * explanatory state the picker shows instead of a link into it.
 *
 * `categoryNames` (#282, 2026-09-24): the names of the claim's
 * `resourceTypeIds`, read from `ResourceType` — Resources' own table. The
 * caller (`ResourcesServiceProvider::registerSlots()`) queries them the
 * same way it already builds `placeRefs`; the explicit "category full"
 * state (`noFreePlacesMessage()`) names them without a new read on the
 * frontend.
 *
 * `eventClosed` (D-RES-15, ADR-0092): the event is concluded, archived or
 * cancelled, so the section lists the places and offers no way to choose or
 * change one — it says the event is over instead.
 */
#[TypeScript]
final class SeatSummaryData extends Data
{
    /**
     * @param  list<string>  $placeRefs
     * @param  list<string>  $categoryNames
     */
    public function __construct(
        public readonly string $registrationId,
        public readonly string $claimState,
        public readonly int $quantity,
        public readonly array $placeRefs,
        public readonly bool $noFreePlaces,
        public readonly SeatingMode $seatingMode,
        /**
         * The registration's tickets and their places (#292 §6.4). Empty for
         * a registration with no admissions in the read model, which keeps
         * the registration-level picker.
         *
         * @var list<AdmissionSeatRowData>
         */
        #[DataCollectionOf(AdmissionSeatRowData::class)]
        public readonly array $admissions = [],
        /** @var list<string> */
        public readonly array $categoryNames = [],
        /** ISO 8601; set when the orga last moved or placed the seat (#279), cleared by the registrant's own pick. */
        public readonly ?string $operatorChangedAt = null,
        /** A row ticket's row card (ADR-0090, design §7.4); null for a single ticket. */
        public readonly ?SeatSummaryRowData $row = null,
        /** The event is closed (concluded, archived, cancelled): no seat can be chosen or changed here any more. */
        public readonly bool $eventClosed = false,
    ) {}

    /**
     * Named `of*` rather than `from*` (.ai/rules/data.md).
     *
     * @param  list<string>  $placeRefs
     * @param  list<AdmissionSeatRowData>  $admissions
     * @param  list<string>  $categoryNames
     */
    public static function ofClaim(ResourceClaim $claim, array $placeRefs, bool $noFreePlaces, array $admissions = [], array $categoryNames = [], ?SeatSummaryRowData $row = null, bool $eventClosed = false): self
    {
        return new self(
            registrationId: $claim->registration_id,
            claimState: $claim->state->value,
            quantity: $claim->quantity,
            placeRefs: $placeRefs,
            noFreePlaces: $noFreePlaces,
            seatingMode: $claim->seating_mode,
            admissions: $admissions,
            categoryNames: $categoryNames,
            operatorChangedAt: $claim->operator_changed_at?->toIso8601String(),
            row: $row,
            eventClosed: $eventClosed,
        );
    }
}
