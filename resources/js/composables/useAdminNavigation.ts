import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { filterNavGroups } from '@/lib/navSearch';

export type AdminNavItem = {
    module: string;
    /** The sidebar group; the owning module unless the entry names another. */
    group: string;
    label: string;
    /** The untranslated English label, which the sidebar search matches too. */
    labelSource: string;
    url: string;
    icon: string | null;
    order: number;
    external: boolean;
    /** Resolved per request by the backend's `NavigationItem` (D-SUP-13). */
    badge: number | null;
    /** The letter after `g` that opens the entry; declared by its module (D-SRC-12). */
    shortcut: string | null;
};

/**
 * 'game-ops' -> 'Game Ops' — group label from the module's kebab-case name.
 * The result is a catalog key: the template translates it where it renders.
 */
function humanizeModule(module: string): string {
    return module
        .split('-')
        .map((word) =>
            word.length > 0 ? word[0].toUpperCase() + word.slice(1) : word,
        )
        .join(' ');
}

/**
 * The console's menu as the sidebar and the search palette both read it: the
 * shared `admin.navigation` prop, grouped by the entry's group and filtered by the
 * same rule (`filterNavGroups`), so a menu hit in the palette is one the sidebar
 * would show for the same text.
 */
export function useAdminNavigation() {
    const page = usePage();

    const admin = computed(
        () =>
            page.props.admin as {
                operatorName: string | null;
                /** Shared by the server so the shell needs no wayfinder barrel (#653). */
                dashboardUrl: string;
                /** The account's switch for plain-key shortcuts (D-SRC-13); on unless it was turned off. */
                shortcuts?: boolean;
                navigation: AdminNavItem[];
                /** The exact build; null unless a signed-in console user is looking. */
                instance: Konventix.Platform.Data.InstanceVersionData | null;
            } | null,
    );

    function groupsFor(query: string) {
        const byModule = new Map<string, AdminNavItem[]>();

        for (const item of admin.value?.navigation ?? []) {
            const items = byModule.get(item.group) ?? [];
            items.push(item);
            byModule.set(item.group, items);
        }

        return filterNavGroups(
            Array.from(byModule.entries()).map(([module, items]) => ({
                module,
                label: trans(humanizeModule(module)),
                source: humanizeModule(module),
                items,
            })),
            query,
        );
    }

    return { admin, groupsFor };
}
