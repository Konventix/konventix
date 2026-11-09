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
        /** A sentence shown under the tabs of this page, or null (#759: the label stations tab warns when the rules print nothing). */
        public readonly ?string $notice = null,
    ) {}

    public static function ofEvent(EventSummary $summary, string $current, ?string $notice = null): self
    {
        return new self(
            eventId: $summary->event_id,
            eventName: $summary->name ?? $summary->event_id,
            tabs: EntranceTabs::visible(),
            current: $current,
            notice: $notice,
        );
    }
}
