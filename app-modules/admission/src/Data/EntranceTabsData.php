<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\EntranceTabs;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What every Einlass tab page hands its `EntranceTabs` wrapper (entrance PWA
 * design §4): the event, the slugs the user may open and the one they are on.
 */
#[TypeScript]
final class EntranceTabsData extends Data
{
    /**
     * @param  list<string>  $tabs
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly array $tabs,
        public readonly string $current,
    ) {}

    public static function ofEvent(EventSummary $summary, string $current): self
    {
        return new self(
            eventId: $summary->event_id,
            eventName: $summary->name ?? $summary->event_id,
            tabs: EntranceTabs::visible(),
            current: $current,
        );
    }
}
