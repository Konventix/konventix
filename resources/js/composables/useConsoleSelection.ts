import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * The operator's current pick of brand and event in the console shell
 * (ADR-0029), shared on every admin-host page as `admin.selection`. Read-only
 * here — `AdminSelectionBar` owns writing it — and null off the admin host,
 * where there is no operator context to share it from.
 *
 * Lists that span brands or events read it as the default of their own
 * filter; see `seedSelectionFilter()` in `useDataTable.ts` for why they also
 * need to know whether a selection exists at all.
 */
export type ConsoleSelection = {
    // Who is looking (#163): an operator user sees every brand and may pick
    // "All brands"; a brand user sees only the brands they hold a role on.
    // null for a guest on the admin host.
    kind: 'operator' | 'brand' | null;
    allBrandsAllowed: boolean;
    brandId: string | null;
    eventId: string | null;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    eventsAvailable: boolean;
    // false on operator-level pages (D-SEL-04): the selection does not apply
    // there, so the bar greys out.
    applies: boolean;
    // The console header's live pill (#342): every event in `running` state
    // across all of the operator's brands, not narrowed to `brandId`.
    running: {
        id: string;
        name: string;
        brandId: string;
        slug: string;
        url: string;
    }[];
};

export function useConsoleSelection() {
    const page = usePage();

    return computed<ConsoleSelection | null>(
        () =>
            (
                page.props.admin as {
                    selection?: ConsoleSelection;
                } | null
            )?.selection ?? null,
    );
}
