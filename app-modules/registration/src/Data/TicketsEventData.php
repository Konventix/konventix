<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Platform\Dashboard\TimelineEvent;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's next event on the dashboard's tickets card (#514), with its ticket types. */
#[TypeScript]
final class TicketsEventData extends Data
{
    /**
     * @param  array<int, TicketTypeAvailabilityData>  $types
     */
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly bool $running,
        /** @var array<int, TicketTypeAvailabilityData> */
        #[DataCollectionOf(TicketTypeAvailabilityData::class)]
        public readonly array $types,
    ) {}

    /**
     * @param  list<array{id: string, name: string, sold: int, capacity: int|null, remaining: int|null, offer: string, salesStart: string|null, editUrl: string, row: array{rows: int, people: int, seats: int}|null}>  $typeRows  EventRegistrationStats::ticketTypes()
     */
    public static function of(TimelineEvent $event, string $brandName, array $typeRows): self
    {
        return new self(
            brandId: $event->brandId,
            brandName: $brandName,
            eventId: $event->id,
            eventName: $event->name,
            running: $event->running,
            types: array_map(
                fn (array $row): TicketTypeAvailabilityData => new TicketTypeAvailabilityData(
                    $row['id'],
                    $row['name'],
                    $row['sold'],
                    $row['capacity'],
                    $row['row'] === null ? null : new RowTicketFiguresData(...$row['row']),
                ),
                $typeRows,
            ),
        );
    }
}
