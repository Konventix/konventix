import type { ComputedRef } from 'vue';
import { computed } from 'vue';
import type { ConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { seedSelectionFilter } from '@/composables/useDataTable';
import type { SelectionChip } from '@/lib/selectionFilters';
import { selectionChips, selectionFilterDef } from '@/lib/selectionFilters';

type Option = { id: string; name: string };

/**
 * The initial filter state of a list whose brand (and event) filter defaults
 * from the console selection: the echoed filters with `brand`/`event` run
 * through `seedSelectionFilter()`. `hasEvent` is false for brand-bound lists.
 */
export function seedSelectionFilters<T extends DataTableFilters>(
    echoed: T,
    selection: ConsoleSelection | null,
    hasEvent: boolean,
): T {
    return {
        ...echoed,
        brand: seedSelectionFilter(
            echoed.brand as string | null,
            selection?.brandId,
        ),
        ...(hasEvent
            ? {
                  event: seedSelectionFilter(
                      echoed.event as string | null,
                      selection?.eventId,
                  ),
              }
            : {}),
    };
}

/**
 * The page-side half of D-SEL-01/D-SEL-03 for lists other than the
 * registrations reference: the brand/event filter definitions, the
 * "differs from the selection" chips, the reset handler and the
 * brand-change-drops-event rule. Labels come in from the page so that the
 * translation keys stay with the module that owns the page.
 */
export function useSelectionListFilters(options: {
    table: {
        filters: DataTableFilters;
        setFilter: (name: string, value: string | null) => void;
        navigate: (overrides?: DataTableFilters) => void;
    };
    selection: ComputedRef<ConsoleSelection | null>;
    echoed: () => { brand?: string | null; event?: string | null };
    brands: () => Option[];
    /** null for a brand-bound list: no event filter, no event chip. */
    events: (() => Option[]) | null;
    labels: {
        brands: string;
        events: string;
        allBrands: string;
        allEvents: string;
    };
}): {
    selectionDefs: ComputedRef<DataTableFilterDef[]>;
    chips: ComputedRef<SelectionChip[]>;
    onFilterChange: (name: string, value: string | null) => void;
    onReset: (name: 'brand' | 'event') => void;
} {
    const { table, selection, labels } = options;

    const selectionDefs = computed<DataTableFilterDef[]>(() => [
        selectionFilterDef(
            'brand',
            labels.brands,
            options.echoed().brand ?? null,
            options.brands(),
        ),
        ...(options.events === null
            ? []
            : [
                  selectionFilterDef(
                      'event',
                      labels.events,
                      options.echoed().event ?? null,
                      options.events(),
                  ),
              ]),
    ]);

    /**
     * Picking a brand drops the event filter, as `AdminSelectionBar.pickBrand`
     * does in the shell: the event belonged to the brand just replaced.
     */
    function onFilterChange(name: string, value: string | null): void {
        if (name === 'brand' && options.events !== null) {
            table.filters.event = undefined;
        }

        table.setFilter(name, value);
    }

    const chips = computed(() =>
        selectionChips({
            filters: options.echoed(),
            selection: selection.value,
            brandName: (id) =>
                id === null
                    ? labels.allBrands
                    : (options.brands().find((brand) => brand.id === id)
                          ?.name ??
                      selection.value?.brands.find((brand) => brand.id === id)
                          ?.name ??
                      id),
            eventName: (id) =>
                id === null
                    ? labels.allEvents
                    : ((options.events ?? (() => []))().find(
                          (event) => event.id === id,
                      )?.name ??
                      selection.value?.events.find((event) => event.id === id)
                          ?.name ??
                      id),
            hasEvent: options.events !== null,
        }),
    );

    /** Reset drops the parameter (not `all`): absent means "use the selection". */
    function onReset(name: 'brand' | 'event'): void {
        table.filters[name] = undefined;

        if (name === 'brand' && options.events !== null) {
            table.filters.event = undefined;
        }

        table.navigate({ page: undefined });
    }

    return { selectionDefs, chips, onFilterChange, onReset };
}
