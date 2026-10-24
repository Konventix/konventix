<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the `ticket-stats` editor is handed through the editor-context hook
 * (D-PLT-15, `Blocks\ProvidesEditorContext`): the registration types of the
 * brand's events that grant an admission or a seat (D-REG-34; the others
 * never show), the editor groups them by `eventId` under the event it
 * picked from the composer's shared `events` list. Nothing is fetched by the
 * editor afterwards.
 */
#[TypeScript]
final class TicketStatsEditorOptionsData extends Data
{
    /**
     * @param  list<TicketStatsEditorTypeData>  $types
     */
    public function __construct(
        /** @var list<TicketStatsEditorTypeData> */
        #[DataCollectionOf(TicketStatsEditorTypeData::class)]
        public readonly array $types,
    ) {}
}
