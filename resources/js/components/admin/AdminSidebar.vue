<script setup lang="ts">
// Operator console shell (ADR-0029), ported concept from LanCore's
// AppSidebar: collapsible groups — one per module, derived from the shared
// `admin.navigation` prop Platform's NavigationRegistry contributes — plus a
// live client-side search filter and pinned favorites the user can drag into
// their own order (ADR-0042).
import { Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import AdminFavoritesNav from '@/components/admin/AdminFavoritesNav.vue';
import AdminInstanceVersion from '@/components/admin/AdminInstanceVersion.vue';
import AdminNavGroup from '@/components/admin/AdminNavGroup.vue';
import AdminNavLink from '@/components/admin/AdminNavLink.vue';
import AdminSidebarSearch from '@/components/admin/AdminSidebarSearch.vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import NavUser from '@/components/NavUser.vue';
import { Button } from '@/components/ui/button';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarFooter,
    useSidebar,
} from '@/components/ui/sidebar';
import { useAdminFavorites } from '@/composables/useAdminFavorites';
import { useCookieSettingsDialog } from '@/composables/useCookieSettingsDialog';
import { closeOnNavigate } from '@/lib/closeOnNavigate';
import { iconFor } from '@/lib/navIcons';
import { filterNavGroups } from '@/lib/navSearch';

type AdminNavItem = {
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

const page = usePage();

const admin = computed(
    () =>
        page.props.admin as {
            operatorName: string | null;
            /** Shared by the server so the shell needs no wayfinder barrel (#653). */
            dashboardUrl: string;
            navigation: AdminNavItem[];
            /** The exact build; null unless a signed-in console user is looking. */
            instance: Konventix.Platform.Data.InstanceVersionData | null;
        } | null,
);

const { favorites, isPinned, toggle, reorder } = useAdminFavorites();
const { open: openCookieSettings } = useCookieSettingsDialog();
const { openMobile, setOpenMobile } = useSidebar();

/**
 * `AdminLayout` keeps this sidebar mounted across visits (`resources/js/app.ts`),
 * so the mobile sheet would otherwise stay open across a navigation that
 * should have closed it. A tap on the already-active item never reaches this
 * handler — Inertia forces `replace` for a same-URL visit and skips the
 * `navigate` event for it — so `AdminNavLink` and `AdminFavoritesNav` close
 * the sheet from their own `activate` emit instead, through `closeFromTap`
 * below, which also hands focus to `#main-content` for that case (#343 I1).
 */
let closeHandlers: ReturnType<typeof closeOnNavigate> | null = null;

function closeMobileSheetFromTap(): void {
    closeHandlers?.closeFromTap();
}

onMounted(() => {
    closeHandlers = closeOnNavigate(router, {
        isOpen: () => openMobile.value,
        close: () => setOpenMobile(false),
    });

    onUnmounted(closeHandlers.off);
});

/**
 * A pinned favorite stores only a label and a URL; whether that URL is an
 * Inertia page is known here, from the entry it was pinned from.
 */
const externalUrls = computed(
    () =>
        new Set(
            (admin.value?.navigation ?? [])
                .filter((item) => item.external)
                .map((item) => item.url),
        ),
);

const searchQuery = ref('');
const searchActive = computed(() => searchQuery.value.trim().length > 0);

const groups = computed(() => {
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
        searchQuery.value,
    );
});
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <!--
                            Collapsed, the logo alone (#320). Its own square
                            box fills the 32 px collapsed button and keeps the
                            mark out of the button's `[&>svg]:size-4`; the two
                            text lines hide rather than show a letter each
                            through the button's overflow.
                        -->
                        <Link :href="admin?.dashboardUrl ?? '/admin'">
                            <div
                                class="flex aspect-square size-8 shrink-0 items-center justify-center"
                            >
                                <AppLogoIcon
                                    class="size-6 fill-current text-sidebar-foreground"
                                />
                            </div>
                            <div
                                class="grid flex-1 text-left leading-tight group-data-[collapsible=icon]:hidden"
                            >
                                <span class="truncate text-sm font-semibold">
                                    {{ admin?.operatorName ?? $t('Operator') }}
                                </span>
                                <span
                                    class="truncate text-xs text-sidebar-foreground/60"
                                >
                                    {{ $t('Admin console') }}
                                </span>
                            </div>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <AdminSidebarSearch v-model="searchQuery" />
        </SidebarHeader>

        <SidebarContent>
            <AdminFavoritesNav
                :favorites="favorites"
                :external-urls="externalUrls"
                @unpin="toggle"
                @reorder="reorder"
                @activate="closeMobileSheetFromTap"
            />

            <AdminNavGroup
                v-for="group in groups"
                :key="group.module"
                :label="group.label"
                :search-active="searchActive"
            >
                <SidebarMenu>
                    <AdminNavLink
                        v-for="{ item, englishHint } in group.items"
                        :key="item.url"
                        :label="item.label"
                        :english-hint="englishHint"
                        :url="item.url"
                        :icon="iconFor(item.icon)"
                        :external="item.external"
                        :badge="item.badge"
                        :pinned="isPinned(item.url)"
                        @toggle-pin="toggle(item)"
                        @activate="closeMobileSheetFromTap"
                    />
                </SidebarMenu>
            </AdminNavGroup>
        </SidebarContent>

        <SidebarFooter>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                class="justify-start text-text-muted"
                @click="openCookieSettings()"
            >
                {{ $t('Cookie settings') }}
            </Button>
            <AdminInstanceVersion
                v-if="admin?.instance"
                :instance="admin.instance"
            />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
</template>
