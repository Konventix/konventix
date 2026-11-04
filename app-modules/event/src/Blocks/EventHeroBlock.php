<?php

declare(strict_types=1);

namespace Konventix\Event\Blocks;

use Konventix\Event\Data\Blocks\EventHeroBlockData;
use Konventix\Event\Data\Blocks\EventHeroResolvedData;
use Konventix\Event\Models\Event;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Sales\EventCapacity;

/**
 * Event's own static-page block: a hero section built from a specific
 * event's wall-clock schedule and venue.
 *
 * This is ADR-0003's cross-module proof in block form — Platform never
 * learns Event exists, it only sees a `BlockType`. The stored payload is
 * just the event's ULID (module-map.md: reference foreign entities by ID,
 * never leak an Eloquent model); `resolve()` looks the event up with
 * Event's own model, inside Event, and hands back plain scalars.
 *
 * Viewer-independent (D-PLT-15): the schedule and venue are the event's,
 * the same for everyone.
 *
 * With the "Show capacity" switch on (D-EVT-16, #623) it also carries the
 * share of seats taken, asked of Platform's `Sales\EventCapacity` (Registration
 * binds it: the `ticket-stats` block's event-wide sum, so both blocks agree;
 * unbound it answers null and the hero draws no bar). With the switch off
 * nothing is asked at all. The figure is as old as the ticket-stats snapshot
 * (30 s) plus the composition and guest-page caches (`platform.page_cache.ttl`,
 * 60 s each by default) — seconds to a few minutes, like that block. It does
 * not implement `LimitsCacheTtl`: that interface shortens the page for a
 * moment the block *knows* it flips at (a sale opening), and a capacity has
 * no such moment.
 */
final class EventHeroBlock implements BlockType, HasBlockEditor, ResolvesBlockProps, ViewerIndependent
{
    public function key(): string
    {
        return 'event-hero';
    }

    public function module(): string
    {
        return 'event';
    }

    public function component(): string
    {
        return 'event/blocks/EventHeroBlock';
    }

    public function dataClass(): string
    {
        return EventHeroBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $payload = EventHeroBlockData::from($data);

        // BelongsToBrand's global scope already restricts this to the
        // current brand's events, so a stale or cross-brand event ULID
        // resolves to null rather than another brand's event.
        $event = Event::query()->with('venues')->find($payload->eventId);

        // The banner the same way the landing page resolves it: through the
        // library, which answers null for a deleted picture.
        $banner = $event?->banner_media_id === null
            ? null
            : app(MediaLibrary::class)->referenceFor((string) $event->banner_media_id, absolute: false);

        $srcset = $banner === null ? null : app(MediaLibrary::class)->srcsetFor((string) $event->banner_media_id, absolute: false);

        return EventHeroResolvedData::forEvent($event, $banner, $this->capacityPercent($payload, $event), $srcset)->toArray();
    }

    /**
     * Whole percent of seats taken, or null: the switch is off, the event is
     * not found, or Registration has no figures for it (no ceiling, not
     * listed publicly, no types, or no Registration at all).
     */
    private function capacityPercent(EventHeroBlockData $payload, ?Event $event): ?int
    {
        if (! $payload->showCapacity || $event === null) {
            return null;
        }

        return app(EventCapacity::class)->forEvent((string) $event->brand_id, (string) $event->getKey())?->percentTaken();
    }

    public function label(): string
    {
        return 'Event hero';
    }

    public function editorComponent(): string
    {
        return 'event/blocks/editors/EventHeroEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['eventId' => '', 'showCapacity' => false];
    }
}
