<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The turnout card's answer (#515): every event of the selected brands that
 * ended in the period and had guest tickets, by end (then name), and the
 * totals of both figures.
 */
#[TypeScript]
final class TurnoutCardData extends Data
{
    /**
     * @param  array<int, TurnoutEventData>  $events
     */
    public function __construct(
        /** @var array<int, TurnoutEventData> */
        #[DataCollectionOf(TurnoutEventData::class)]
        public readonly array $events,
        public readonly int $checkedIn,
        public readonly int $guestTickets,
    ) {}

    /**
     * @param  array<string, list<array{eventId: string, eventName: string, endsAt: string, checkedIn: int, guestTickets: int}>>  $perBrand  brand id => TurnoutPerEvent::forBrand()
     * @param  array<string, string>  $brandNames
     */
    public static function of(array $perBrand, array $brandNames): self
    {
        $rows = [];

        foreach ($perBrand as $brandId => $events) {
            foreach ($events as $event) {
                $rows[] = [...$event, 'brandId' => (string) $brandId];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['endsAt'], $a['eventName']] <=> [$b['endsAt'], $b['eventName']]);

        $events = array_map(fn (array $row): TurnoutEventData => new TurnoutEventData(
            brandId: $row['brandId'],
            brandName: $brandNames[$row['brandId']] ?? $row['brandId'],
            eventId: $row['eventId'],
            eventName: $row['eventName'],
            checkedIn: $row['checkedIn'],
            guestTickets: $row['guestTickets'],
        ), $rows);

        return new self(
            events: $events,
            checkedIn: (int) array_sum(array_column($rows, 'checkedIn')),
            guestTickets: (int) array_sum(array_column($rows, 'guestTickets')),
        );
    }
}
