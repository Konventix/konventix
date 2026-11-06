<?php

declare(strict_types=1);

namespace Konventix\Agenda\Data;

use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Models\AgendaItem;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A programme entry as the console editor lists it: {@see AgendaItemData}'s
 * fields, in its order, plus the two the buttons per row need. `state` and
 * `cancelledReason` change through the publish and cancel Actions, never
 * through the form, which is why `AgendaItemData` carries neither.
 */
#[TypeScript]
final class AgendaEditorItemData extends Data
{
    public function __construct(
        public readonly ?string $id,
        public readonly string $title,
        public readonly ?string $description,
        public readonly ?string $trackId,
        public readonly ?string $locationId,
        public readonly ?string $locationNote,
        public readonly ?string $speaker,
        public readonly ?string $startsAt,
        public readonly ?string $endsAt,
        public readonly ?string $competitionPause,
        public readonly ?float $competitionPauseFactor,
        public readonly ItemState $state,
        public readonly ?string $cancelledReason,
    ) {}

    public static function ofModel(AgendaItem $item): self
    {
        $fields = AgendaItemData::fromModel($item);

        return new self(
            id: $fields->id,
            title: $fields->title,
            description: $fields->description,
            trackId: $fields->trackId,
            locationId: $fields->locationId,
            locationNote: $fields->locationNote,
            speaker: $fields->speaker,
            startsAt: $fields->startsAt,
            endsAt: $fields->endsAt,
            competitionPause: $fields->competitionPause,
            competitionPauseFactor: $fields->competitionPauseFactor,
            state: $item->state,
            cancelledReason: $item->cancelled_reason,
        );
    }

    /**
     * @param  iterable<AgendaItem>  $items
     * @return list<self>
     */
    public static function ofModels(iterable $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            $rows[] = self::ofModel($item);
        }

        return $rows;
    }
}
