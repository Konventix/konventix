<?php

declare(strict_types=1);

namespace Konventix\Agenda\Data;

use Konventix\Agenda\Models\AgendaItem;
use Spatie\LaravelData\Data;

/**
 * A programme entry as the token API answers it (#662): `AgendaItemData` plus
 * what the editor's two buttons per row need, the lifecycle `state` (`draft`,
 * `published`, `cancelled`) and the reason a cancelled item carries. Both are
 * read-only: they change through the publish and cancel endpoints.
 */
final class AgendaItemRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $state,
        public readonly ?string $cancelledReason,
        public readonly ?string $description,
        public readonly ?string $trackId,
        public readonly ?string $locationId,
        public readonly ?string $locationNote,
        public readonly ?string $speaker,
        public readonly ?string $startsAt,
        public readonly ?string $endsAt,
        public readonly ?string $competitionPause,
        public readonly ?float $competitionPauseFactor,
    ) {}

    public static function ofItem(AgendaItem $item): self
    {
        return new self(
            id: $item->id,
            title: $item->title,
            state: $item->state->value,
            cancelledReason: $item->cancelled_reason,
            description: $item->description,
            trackId: $item->track_id,
            locationId: $item->location_id,
            locationNote: $item->location_note,
            speaker: $item->speaker,
            startsAt: $item->starts_at?->toIso8601String(),
            endsAt: $item->ends_at?->toIso8601String(),
            competitionPause: $item->competition_pause?->value,
            competitionPauseFactor: $item->competitionPauseFactor(),
        );
    }
}
