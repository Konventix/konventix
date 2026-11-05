import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { useAdminNavigation } from '@/composables/useAdminNavigation';
import { consoleShortcutsSuppressed } from '@/composables/useConsoleShortcutSuppression';
import { useSearchPalette } from '@/composables/useSearchPalette';
import { useShortcutHelp } from '@/composables/useShortcutHelp';
import { createConsoleShortcuts, isMacPlatform } from '@/lib/consoleShortcuts';
import type { ShortcutTarget } from '@/lib/consoleShortcuts';

/** The marker on the sidebar's menu filter, which `/` and `s` put focus in. */
export const SEARCH_FIELD_SELECTOR = '[data-console-search-field]';

/**
 * Wires the console's keyboard shortcuts (#677, D-SRC-12) to the page: one
 * `keydown` listener on the window while the console shell is mounted. The
 * shell is the only place it is installed, so public brand pages and the door
 * app have no shortcuts at all.
 *
 * The letters come from the navigation the server already filtered to what the
 * person may open, so a key exists only for a page the menu shows.
 */
export function useConsoleShortcuts() {
    const { admin } = useAdminNavigation();
    const palette = useSearchPalette();
    const help = useShortcutHelp();
    const isMac = isMacPlatform();

    /** D-SRC-13: absent means on, as for an account that never chose. */
    const plainKeys = computed(() => admin.value?.shortcuts !== false);

    const targets = computed<ShortcutTarget[]>(() =>
        (admin.value?.navigation ?? []).map((item) => ({
            shortcut: item.shortcut ?? null,
            url: item.url,
            label: item.label,
            external: item.external,
        })),
    );

    /**
     * The sidebar field when it is on screen; otherwise (collapsed sidebar,
     * or a phone with the sheet closed) the palette, which is the same search.
     */
    function focusSearch(): void {
        const field = document.querySelector<HTMLElement>(
            SEARCH_FIELD_SELECTOR,
        );

        if (field !== null && field.getClientRects().length > 0) {
            field.focus();

            return;
        }

        palette.open();
    }

    const shortcuts = createConsoleShortcuts({
        isMac,
        plainKeys: () => plainKeys.value,
        suppressed: consoleShortcutsSuppressed,
        targets: () => targets.value,
        openPalette: () => palette.open(),
        openHelp: () => help.open(),
        focusSearch,
        visit: (target) => {
            // Horizon and Pulse are not Inertia pages: a visit would show their
            // HTML in the error modal.
            if (target.external) {
                window.location.assign(target.url);

                return;
            }

            router.visit(target.url);
        },
    });

    onMounted(() => window.addEventListener('keydown', shortcuts.handle));
    onBeforeUnmount(() => {
        window.removeEventListener('keydown', shortcuts.handle);
        shortcuts.reset();
    });

    return { plainKeys, isMac };
}
