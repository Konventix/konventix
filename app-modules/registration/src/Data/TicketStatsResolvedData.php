<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\EventSummary;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props for the `ticket-stats` block's Vue component.
 *
 * `found: false` is the graceful shape for an event the block may not show:
 * a ULID that no longer resolves, another brand's event (the
 * `BelongsToBrand` scope hides it), or one that is a draft, unlisted or
 * archived — a static page is addressed by no event, so it owes
 * `EventSummary::scopeListedPublicly()` as `tickets-for-event` does. The
 * component renders nothing rather than failing the page.
 */
#[TypeScript]
final class TicketStatsResolvedData extends Data
{
    /**
     * @param  'numbers'|'status'  $display
     * @param  list<TicketStatsRowData>  $rows
     */
    public function __construct(
        public readonly bool $found,
        public readonly ?string $heading,
        #[LiteralTypeScriptType("'numbers' | 'status'")]
        public readonly string $display,
        /** @var list<TicketStatsRowData> */
        #[DataCollectionOf(TicketStatsRowData::class)]
        public readonly array $rows = [],
    ) {}

    /**
     * Named `of*` rather than `from*` on purpose: laravel-data routes every
     * public static `from*` method through its magic-creation resolver
     * (.ai/rules/data.md).
     *
     * @param  'numbers'|'status'  $display
     * @param  list<TicketStatsRowData>  $rows
     */
    public static function ofSummary(EventSummary $summary, ?string $label, string $display, array $rows): self
    {
        return new self(
            found: true,
            // A cleared editor input arrives as '' — that is "no label", and
            // the event's name is the sensible default.
            heading: filled($label) ? $label : $summary->name,
            display: $display,
            rows: $rows,
        );
    }

    public static function notFound(): self
    {
        return new self(found: false, heading: null, display: TicketStatsBlockData::DISPLAY_NUMBERS, rows: []);
    }
}
