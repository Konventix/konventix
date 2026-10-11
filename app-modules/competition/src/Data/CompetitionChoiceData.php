<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A competition as the "Competition prizes" block editor lists it: name,
 * the event it runs at, and its status — the editor says a draft renders
 * nothing.
 */
#[TypeScript]
final class CompetitionChoiceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $eventName,
        public readonly string $status,
    ) {}

    /**
     * Event names from this module's own event read model, one query for
     * the list, escaping `BrandScope` (the console has no brand).
     *
     * @param  iterable<Competition>  $competitions
     * @return list<self>
     */
    public static function listOf(iterable $competitions): array
    {
        $rows = collect($competitions)->values();

        /** @var array<string, string|null> $eventNames */
        $eventNames = EventSummary::withoutBrandScope()
            ->whereIn('event_id', $rows->pluck('event_id')->unique()->values()->all())
            ->pluck('name', 'event_id')
            ->all();

        return array_values($rows->map(fn (Competition $competition): self => new self(
            id: (string) $competition->getKey(),
            name: $competition->name,
            eventName: $eventNames[$competition->event_id] ?? null,
            status: $competition->status->value,
        ))->all());
    }
}
