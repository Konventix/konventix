<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

/**
 * What the owning module says about one room subject (ADR-0078): its brand
 * and event — `event_id` drives the close-and-sweep clock — a title already
 * translated for the current locale, the path of its page on the brand
 * origin, and how many days its lines outlive the event (30 | 30 | 90).
 */
final readonly class RoomSubjectDescription
{
    public function __construct(
        public string $brandId,
        public ?string $eventId,
        public string $title,
        public ?string $url,
        public int $retentionDays,
    ) {}
}
