<?php

declare(strict_types=1);

namespace Konventix\Registration\Lookups;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Registration\Models\EventSummary;

/**
 * Registration's own event read model (ADR-0004) as the console's pickers
 * and labels read it — never Event's tables. Not a Query: it reads display
 * data for a page whose Query has already checked the capability, through
 * `withoutBrandScope()`, which narrows a brand user's request to their brand
 * by itself (#163).
 */
final class ConsoleEventSummaries
{
    /**
     * A list's event filter, narrowed by the brand filter so picking a brand
     * does not leave another brand's events on offer.
     *
     * @return list<array{id: string, name: string}>
     */
    public function filterOptions(?string $brandId): array
    {
        return array_values(EventSummary::withoutBrandScope()
            ->when($brandId !== null, fn ($query) => $query->forBrand($brandId))
            ->orderBy('name')
            ->get(['event_id', 'name'])
            ->map(fn (EventSummary $summary): array => ['id' => $summary->event_id, 'name' => $summary->name])
            ->all());
    }

    /**
     * One brand's events for an editor. An archived event already named by
     * the edited row (`$include`) stays on offer, or saving would silently
     * move it.
     *
     * @return list<array{id: string, name: string}>
     */
    public function optionsOfBrand(string $brandId, ?string $include = null): array
    {
        return array_values(EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('event_id', $include))
            ->orderBy('name')
            ->get(['event_id', 'name'])
            ->map(fn (EventSummary $summary): array => ['id' => $summary->event_id, 'name' => $summary->name])
            ->all());
    }

    /**
     * The type editor's event picker: archived events are not offered — but
     * one already referenced by the type stays in the list, or editing that
     * type's name would silently move it to another event.
     *
     * @return list<array{id: string, name: string, brandId: string}>
     */
    public function typeEditorOptions(?string $brandId = null, ?string $include = null): array
    {
        return array_values(EventSummary::withoutBrandScope()
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('event_id', $include))
            ->orderBy('name')
            ->get()
            ->map(fn (EventSummary $summary): array => [
                'id' => $summary->event_id,
                'name' => $summary->name,
                'brandId' => $summary->brand_id,
            ])
            ->all());
    }

    public function nameOf(string $eventId): ?string
    {
        $name = EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('name');

        return is_string($name) ? $name : null;
    }

    public function slugOf(string $eventId): ?string
    {
        $slug = EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('slug');

        return is_string($slug) ? $slug : null;
    }

    /**
     * Name and slug of exactly the events a page shows, in one read.
     *
     * @param  list<string>  $eventIds
     * @return Collection<string, EventSummary>
     */
    public function byEventIds(array $eventIds): Collection
    {
        /** @var Collection<string, EventSummary> */
        return EventSummary::withoutBrandScope()
            ->whereIn('event_id', $eventIds)
            ->get(['event_id', 'name', 'slug'])
            ->keyBy('event_id');
    }
}
