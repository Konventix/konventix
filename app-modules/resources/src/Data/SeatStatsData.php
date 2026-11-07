<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use stdClass;

/**
 * The seat figures of one event's published plans (#92): what the event
 * dashboard's card shows and the token API answers. `plans` is empty without
 * a published plan. `unplaced` counts the claims that need an organiser's hand.
 */
#[TypeScript]
final class SeatStatsData extends Data
{
    /**
     * @param  list<PlanSeatStatsData>  $plans
     */
    public function __construct(
        #[DataCollectionOf(PlanSeatStatsData::class)]
        public readonly array $plans,
        public readonly int $unplaced,
        public readonly SeatStatsTotalData $total,
    ) {}

    /**
     * @param  Collection<int, stdClass>  $rows  `EventPlanSeatsQuery`'s rows
     */
    public static function ofRows(Collection $rows, int $unplaced): self
    {
        $plans = array_values($rows->map(/** @param object{plan_id: string, name: string, floor_label: ?string, places: int|string, blocked: int|string, booked: int|string, held: int|string} $row */ static function (object $row): PlanSeatStatsData {
            $places = (int) $row->places;
            $blocked = (int) $row->blocked;
            $booked = (int) $row->booked;
            $held = (int) $row->held;

            return new PlanSeatStatsData(
                id: (string) $row->plan_id,
                name: (string) $row->name,
                floorLabel: $row->floor_label === null ? null : (string) $row->floor_label,
                places: $places,
                booked: $booked,
                held: $held,
                blocked: $blocked,
                free: $places - $blocked - $booked - $held,
            );
        })->all());

        $sum = static fn (string $key): int => array_sum(array_map(static fn (PlanSeatStatsData $plan): int => $plan->{$key}, $plans));

        return new self(
            plans: $plans,
            unplaced: $unplaced,
            total: new SeatStatsTotalData(
                places: $sum('places'),
                booked: $sum('booked'),
                held: $sum('held'),
                blocked: $sum('blocked'),
                free: $sum('free'),
            ),
        );
    }
}
