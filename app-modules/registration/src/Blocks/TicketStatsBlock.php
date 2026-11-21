<?php

declare(strict_types=1);

namespace Konventix\Registration\Blocks;

use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Registration\Data\TicketStatsBlockData;
use Konventix\Registration\Data\TicketStatsEditorOptionsData;
use Konventix\Registration\Data\TicketStatsEditorTypeData;
use Konventix\Registration\Data\TicketStatsResolvedData;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\PublicOffers;
use Konventix\Registration\Stats\PublicTicketStats;
use Spatie\LaravelData\Data;

/**
 * Registration's ticket-sales block for static pages (D-REG-25, D-REG-26):
 * how many tickets of an event are sold and how many are left — exact
 * numbers with a bar by default, or just "available / only a few left /
 * sold out" when the operator reduces the block to its status. One event-wide
 * sum, or one row per selected registration type.
 *
 * Registration owns it because Registration owns the ledger. The figures are
 * `Stats\PublicTicketStats`' (SQL aggregates behind the brand cache — never
 * `quota.consumed` as "sold"), the event is read from this module's own
 * `EventSummary` projection (ADR-0004), and Platform sees only a `BlockType`
 * (ADR-0003).
 *
 * Like `tickets-for-event` it gates the *event* as well — a static page is
 * addressed by no event: it owes the listing rule `/shop` owes
 * (`EventSummary::scopeListedPublicly()`) and answers `found: false`
 * otherwise, so a draft event's sales never reach a public page.
 *
 * Viewer-independent (D-PLT-15): the same for everyone, shared by the
 * composition cache and the guest page cache; `cacheTtlFor()` keeps the
 * shared rendering from outliving the next sale boundary, so "starts on…"
 * becomes "on sale" on time. There is no polling: the numbers are those of
 * the page's render, seconds to a few minutes old. The editor gets the
 * brand's registration types that grant an admission or a seat as options
 * (`ProvidesEditorContext`, D-REG-34) and draws a placeholder, because no
 * live preview exists.
 */
final class TicketStatsBlock implements BlockType, HasBlockEditor, LimitsCacheTtl, ProvidesEditorContext, ResolvesBlockProps, ViewerIndependent
{
    /** The most registration types the editor offers: a brand's own catalogue, not a data export. */
    private const int EDITOR_TYPE_LIMIT = 2000;

    public function key(): string
    {
        return 'ticket-stats';
    }

    public function module(): string
    {
        return 'registration';
    }

    public function component(): string
    {
        return 'registration/blocks/TicketStatsBlock';
    }

    public function dataClass(): string
    {
        return TicketStatsBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $payload = TicketStatsBlockData::from($data);

        // `BelongsToBrand`'s global scope already restricts the projection to
        // the current brand, so a stale or cross-brand ULID resolves to null
        // rather than to another brand's event.
        $summary = EventSummary::query()
            ->listedPublicly()
            ->where('event_id', $payload->eventId)
            ->first();

        if ($summary === null) {
            return TicketStatsResolvedData::notFound()->toArray();
        }

        $perType = $payload->mode === TicketStatsBlockData::MODE_TYPES;
        $stats = app(PublicTicketStats::class);

        $rows = $stats->rows(
            $stats->snapshot((string) $summary->brand_id, $summary->event_id),
            $payload->registrationTypeIds,
            $perType,
            $payload->fewLeftThreshold,
            withNumbers: $payload->display === TicketStatsBlockData::DISPLAY_NUMBERS,
        );

        // A `types` block whose types are gone (or never existed), or an event
        // without any, or types that grant neither an admission nor a seat
        // and so are not in the snapshot (D-REG-33): nothing to show, and a
        // block that says nothing is better than one that says "0 of 0".
        if ($rows === []) {
            return TicketStatsResolvedData::notFound()->toArray();
        }

        return TicketStatsResolvedData::ofSummary($summary, $payload->label, $payload->display, $rows)->toArray();
    }

    /**
     * Not past the next sale start or end among the selected types, so
     * "starts on…", "on sale" and "sale ended" flip on time.
     *
     * @param  array<string, mixed>  $data
     */
    public function cacheTtlFor(array $data, int $maxSeconds): int
    {
        $payload = TicketStatsBlockData::from($data);

        $types = RegistrationType::query()
            ->where('event_id', $payload->eventId)
            ->when($payload->registrationTypeIds !== [], fn ($query) => $query->whereKey($payload->registrationTypeIds))
            ->get(['id', 'sales_start', 'sales_end', 'door_starts_at']);

        return PublicOffers::ttlFor($types, $maxSeconds);
    }

    /**
     * The registration types of the brand's events that are not archived,
     * for the editor's type picker; the picker groups them by event under
     * the event the composer's shared `events` list put in the block.
     *
     * A type that grants neither an admission nor a seat is not offered
     * (D-REG-34): the figures leave it out (D-REG-33), so a block that named
     * it would show nothing. The grants live in a JSON column, so the filter
     * is `occupiesCapacity()`'s — the one `PublicTicketStats` applies — over
     * a lazy read, and the limit counts the types that are offered.
     */
    public function editorContext(BlockEditorTarget $target): ?Data
    {
        if ($target->brandId === null) {
            return null;
        }

        $types = RegistrationType::query()
            ->select(['id', 'event_id', 'name', 'visibility', 'grants', 'crew_seat_resource_type_id'])
            ->whereIn('event_id', EventSummary::query()->whereNull('archived_at')->select('event_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->lazy()
            ->filter(static fn (RegistrationType $type): bool => $type->occupiesCapacity())
            ->take(self::EDITOR_TYPE_LIMIT)
            ->collect();

        if ($types->isEmpty()) {
            return null;
        }

        return new TicketStatsEditorOptionsData(
            array_values($types->map(static fn (RegistrationType $type): TicketStatsEditorTypeData => TicketStatsEditorTypeData::ofType($type))->all()),
        );
    }

    public function label(): string
    {
        return __('Ticket sales');
    }

    public function editorComponent(): string
    {
        return 'registration/blocks/editors/TicketStatsEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return [
            'eventId' => '',
            'mode' => TicketStatsBlockData::MODE_EVENT,
            'registrationTypeIds' => [],
            'display' => TicketStatsBlockData::DISPLAY_NUMBERS,
            'fewLeftThreshold' => TicketStatsBlockData::DEFAULT_FEW_LEFT_THRESHOLD,
            'label' => null,
        ];
    }
}
