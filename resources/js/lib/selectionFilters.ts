import type { DataTableFilterDef } from '@/composables/useDataTable';

/**
 * The brand/event filters of console lists default from the console
 * selection (D-SEL-01). The server half is
 * `HasDataTableQuery::resolveSelectionFilter`; the seeding half is
 * `seedSelectionFilter()` in `useDataTable.ts`. This module is the display
 * half: the filter definition and the "differs from the selection" chips.
 */

/** Brand or event filter that clears with `all`, so a cleared list stays cleared. */
export function selectionFilterDef(
    name: 'brand' | 'event',
    label: string,
    value: string | null,
    options: { id: string; name: string }[],
): DataTableFilterDef {
    return {
        name,
        label,
        value,
        options: options.map((option) => ({
            value: option.id,
            label: option.name,
        })),
        clearValue: 'all',
    };
}

/**
 * How the list's echoed filter relates to the console selection: `none` when
 * it shows the selection, `all` when it cleared one, `other` when it shows
 * something else.
 */
export function selectionDeviation(
    echoed: string | null,
    selected: string | null | undefined,
): 'none' | 'all' | 'other' {
    const current = echoed ?? null;
    const wanted = selected ?? null;

    if (current === wanted) {
        return 'none';
    }

    return current === null ? 'all' : 'other';
}

export type SelectionChip = {
    name: 'brand' | 'event';
    deviation: 'all' | 'other';
    currentLabel: string;
    selectedLabel: string;
};

export function selectionChips(input: {
    filters: { brand?: string | null; event?: string | null };
    selection: { brandId: string | null; eventId: string | null } | null;
    brandName: (id: string | null) => string;
    eventName: (id: string | null) => string;
    hasEvent: boolean;
}): SelectionChip[] {
    const { filters, selection } = input;

    if (selection === null) {
        return [];
    }

    const chips: SelectionChip[] = [];

    const brand = selectionDeviation(filters.brand ?? null, selection.brandId);

    if (brand !== 'none') {
        chips.push({
            name: 'brand',
            deviation: brand,
            currentLabel: input.brandName(filters.brand ?? null),
            selectedLabel: input.brandName(selection.brandId),
        });
    }

    if (input.hasEvent) {
        const event = selectionDeviation(
            filters.event ?? null,
            selection.eventId,
        );

        if (event !== 'none') {
            chips.push({
                name: 'event',
                deviation: event,
                currentLabel: input.eventName(filters.event ?? null),
                selectedLabel: input.eventName(selection.eventId),
            });
        }
    }

    return chips;
}

/**
 * The brand a create dialog opens on: the console selection's brand when the
 * dialog offers it (D-SEL-01 — the selection is the list's default, so a
 * record made from that list starts there), else the first option.
 */
export function preselectBrandId(
    brands: { id: string }[],
    selectionBrandId: string | null | undefined,
): string {
    if (
        selectionBrandId !== null &&
        selectionBrandId !== undefined &&
        brands.some((brand) => brand.id === selectionBrandId)
    ) {
        return selectionBrandId;
    }

    return brands[0]?.id ?? '';
}
