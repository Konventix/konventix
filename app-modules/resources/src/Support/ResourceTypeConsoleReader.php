<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Support\Collection;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer silently lowercases
// it (the same trap fixed in AssignPlacesToRegistration.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

/**
 * The reads that hang off a category the console already proved
 * (`ResourceTypesAdminQuery`, R17/R18 pattern): the list's event names and
 * bookable place counts, the event options of the form, the bookable count of
 * one category. No capability of its own. Every place count here is the
 * **bookable** one (`Resource::scopeBookable()`: published, not blocked;
 * deleted rows are already excluded by the default query) — never a raw row
 * count: a seat category's ceiling becomes a hand-typed Registration quota
 * capacity (design §12b, #282), and a raw count would tell the operator to
 * oversell by however many places are still draft, blocked or unpublished.
 * Runs on the admin host, so every query escapes `BrandScope` (ADR-0029).
 */
final class ResourceTypeConsoleReader
{
    /**
     * The event names and bookable place counts the list shows. A grouped
     * count rather than `withCount()`: the latter re-applies BrandScope on
     * the counted model and reads zero on this host.
     *
     * @param  Collection<int, ResourceType>  $types
     * @param  list<string>  $brandIds
     * @return array{eventNames: Collection<string, mixed>, placeCounts: Collection<string, mixed>}
     */
    public function listFigures(Collection $types, array $brandIds): array
    {
        $eventNames = ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('event_id', $types->pluck('event_id')->unique()->all())
            ->pluck('name', 'event_id');

        $placeCounts = BookableResource::withoutBrandScope()
            ->bookable()
            ->selectRaw('resource_type_id, count(*) as aggregate')
            ->whereIn('resource_type_id', $types->pluck('id'))
            ->groupBy('resource_type_id')
            ->pluck('aggregate', 'resource_type_id');

        return ['eventNames' => $eventNames, 'placeCounts' => $placeCounts];
    }

    /**
     * The events this module knows, by name (design §4.7). Optionally
     * narrowed to one brand for the editor, where the type's brand is fixed.
     *
     * @param  list<string>  $brandIds
     * @return list<array{id: string, name: string, brandId: string}>
     */
    public function eventOptions(array $brandIds, ?string $brandId = null): array
    {
        return array_values(ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->orderBy('name')
            ->get()
            ->map(fn (ResourceEventWindow $window): array => [
                'id' => $window->event_id,
                'name' => (string) ($window->name ?? $window->event_id),
                'brandId' => $window->brand_id,
            ])
            ->all());
    }

    /**
     * `Edit.vue` also uses this number to decide whether identity axes are
     * frozen; `UpdateResourceType::guardFrozenAxes()` is the authority on
     * that and guards on *any* place row, published or not, so a draft-only
     * category can still be refused server-side even though this hint reads
     * zero.
     */
    public function bookablePlaces(ResourceType $type): int
    {
        return BookableResource::withoutBrandScope()
            ->where('resource_type_id', $type->getKey())
            ->bookable()
            ->count();
    }
}
