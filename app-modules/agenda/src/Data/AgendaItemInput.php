<?php

declare(strict_types=1);

namespace Konventix\Agenda\Data;

use Spatie\LaravelData\Data;

/**
 * A programme entry as the token API takes it (#662): `AgendaItemData` without
 * the `id` the console's editor carries along, because the path names the item.
 * The rules are `AgendaItemData`'s, so the console and the API refuse the same
 * things; `state` is absent for the same reason as there: publishing and
 * cancelling are their own endpoints.
 *
 * `startsAt`/`endsAt` are ISO 8601 with an offset (`2026-11-20T15:00:00+01:00`);
 * at least one of the two is required.
 */
final class AgendaItemInput extends Data
{
    public function __construct(
        public readonly string $title,
        public readonly ?string $description = null,
        public readonly ?string $trackId = null,
        public readonly ?string $locationId = null,
        public readonly ?string $locationNote = null,
        public readonly ?string $speaker = null,
        public readonly ?string $startsAt = null,
        public readonly ?string $endsAt = null,
        public readonly ?string $competitionPause = null,
        public readonly ?float $competitionPauseFactor = null,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $rules = AgendaItemData::rules();
        unset($rules['id']);

        return $rules;
    }

    public function toData(): AgendaItemData
    {
        return new AgendaItemData(
            id: null,
            title: $this->title,
            description: $this->description,
            trackId: $this->trackId,
            locationId: $this->locationId,
            locationNote: $this->locationNote,
            speaker: $this->speaker,
            startsAt: $this->startsAt,
            endsAt: $this->endsAt,
            competitionPause: $this->competitionPause,
            competitionPauseFactor: $this->competitionPauseFactor,
        );
    }
}
