<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Data\CategoryData;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

/**
 * The two registration-editor slot reads of this module (R18): the type
 * editor's seating fields (`registration.type-editor.seating-fields`, design
 * §9.2/§9.3) and the quota form's category select
 * (`registration.quota-form.categories`, design §12b/#282). A slot's props are
 * part of the host page, which already authorised its viewer, so this class
 * carries no capability of its own and reads under the ambient brand the host
 * controller set (`ResourceType::query()`), exactly as the slot closures did.
 *
 * What the type editor gets — the event's categories as `CategoryData`, each
 * carrying its **bookable** place count (published, not blocked, not deleted —
 * `Resource::scopeBookable()`, the figure the category console labels
 * "Bookable places") — travels beside the category rather than on
 * `CategoryData` itself, because that class also shapes the registrant-facing
 * picker, which has no business showing an operator a quota-sizing number.
 */
final class SeatingCategoryOptions
{
    /**
     * @return array{categories: list<array<string, mixed>>}
     */
    public function forTypeEditor(string $eventId): array
    {
        $types = ResourceType::query()
            ->where('event_id', $eventId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        // Bookable, not raw — the number an operator reads to size a
        // Registration quota, never a count including draft, blocked or
        // deleted places. A grouped count rather than per-type queries,
        // mirroring the category console's list.
        $placeCounts = BookableResource::query()
            ->bookable()
            ->whereIn('resource_type_id', $types->pluck('id'))
            ->selectRaw('resource_type_id, count(*) as aggregate')
            ->groupBy('resource_type_id')
            ->pluck('aggregate', 'resource_type_id');

        return [
            'categories' => array_values($types
                ->map(fn (ResourceType $type): array => [
                    ...CategoryData::fromModel($type)->toArray(),
                    'bookablePlaces' => (int) ($placeCounts[$type->getKey()] ?? 0),
                ])
                ->all()),
        ];
    }

    /**
     * A quota is brand-owned but not event-owned (SPEC.md "Owns" — a Quota
     * may be referenced by types across more than one event), so this lists
     * every category of the brand rather than one event's, carrying
     * `eventName` because two categories of the same brand's different
     * events may share a name.
     *
     * @return array{categories: list<array{id: string, name: string, eventName: ?string}>}
     */
    public function forQuotaForm(): array
    {
        $types = ResourceType::query()->orderBy('name')->get(['id', 'name', 'event_id']);

        $eventNames = ResourceEventWindow::query()
            ->whereIn('event_id', $types->pluck('event_id')->unique())
            ->pluck('name', 'event_id');

        return [
            'categories' => array_values($types
                ->map(fn (ResourceType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                    'eventName' => $eventNames[$type->event_id] ?? null,
                ])
                ->all()),
        ];
    }
}
