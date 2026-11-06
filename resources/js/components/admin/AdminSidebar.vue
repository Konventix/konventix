<script setup lang="ts">
// Operator console shell (ADR-0029), ported concept from LanCore's
// AppSidebar: collapsible groups — one per module, derived from the shared
// `admin.navigation` prop Platform's NavigationRegistry contributes — plus a
// live client-side search filter and pinned favorites the user can drag into
// their own order (ADR-0042).
import { Link, router } from '@inertiajs/vue3';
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
import { useAdminNavigation } from '@/composables/useAdminNavigation';
import { useCookieSettingsDialog } from '@/composables/useCookieSettingsDialog';
import { useSearchPalette } from '@/composables/useSearchPalette';
import { useShortcutHelp } from '@/composables/useShortcutHelp';
import { closeOnNavigate } from '@/lib/closeOnNavigate';
import { iconFor } from '@/lib/navIcons';

const { admin, groupsFor } = useAdminNavigation();

const { favorites, isPinned, toggle, reorder } = useAdminFavorites();
const { open: openCookieSettings } = useCookieSettingsDialog();
const { isMobile, openMobile, setOpenMobile } = useSidebar();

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

const groups = computed(() => groupsFor(searchQuery.value));

const searchPalette = useSearchPalette();
const shortcutHelp = useShortcutHelp();

/** D-SRC-13: the keys are shown only while they work. */
const plainKeys = computed(() => admin.value?.shortcuts !== false);

/**
 * The palette opens over the sheet on a phone and leaves it open: Esc then
 * puts focus back in the field, and a pick closes both through the
 * `navigate` handler above.
 */
function searchEverything(): void {
    searchPalette.open(searchQuery.value.trim());
}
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
            <AdminSidebarSearch
                v-model="searchQuery"
                @search="searchEverything"
            />
        </SidebarHeader>

        <SidebarContent>
            <!--
                D-SRC-01: typing only filters the menu. This row is the other
                way to search — with the same text, and still there when no
                menu item matches (#677). Hidden collapsed, like the field.
            -->
            <div
                v-if="searchActive"
                class="px-2 pt-2 group-data-[collapsible=icon]:hidden"
            >
                <button
                    type="button"
                    data-test="search-everything"
                    class="flex w-full items-center gap-2 rounded-md border border-sidebar-border bg-sidebar px-2 py-1.5 text-left text-sm text-sidebar-foreground transition-colors outline-none hover:bg-sidebar-accent focus-visible:ring-2 focus-visible:ring-sidebar-ring"
                    @click="searchEverything"
                >
                    <span class="min-w-0 flex-1 break-words">{{
                        $t('Search everything for “:term”', {
                            term: searchQuery.trim(),
                        })
                    }}</span>
                    <kbd
                        class="shrink-0 rounded border border-sidebar-border px-1 text-[11px] text-sidebar-foreground/60"
                        aria-hidden="true"
                        >{{ '↵' }}</kbd
                    >
                </button>
                <p
                    v-if="groups.length === 0"
                    class="px-2 pt-2 text-sm text-sidebar-foreground/60"
                    role="status"
                >
                    {{ $t('No menu item matches.') }}
                </p>
            </div>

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
                        :shortcut="plainKeys ? item.shortcut : null"
                        :pinned="isPinned(item.url)"
                        @toggle-pin="toggle(item)"
                        @activate="closeMobileSheetFromTap"
                    />
                </SidebarMenu>
            </AdminNavGroup>
        </SidebarContent>

        <SidebarFooter>
            <!-- On a phone these three live in the user menu (NavUser). -->
            <template v-if="!isMobile">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="justify-start text-text-muted"
                    @click="openCookieSettings()"
                >
                    {{ $t('Cookie settings') }}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="justify-start text-text-muted"
                    data-test="shortcut-help-button"
                    @click="shortcutHelp.open()"
                >
                    {{ $t('Keyboard shortcuts') }}
                    <kbd
                        v-if="plainKeys"
                        class="ml-auto rounded border border-sidebar-border px-1 text-[11px]"
                        aria-hidden="true"
                        >?</kbd
                    >
                </Button>
                <AdminInstanceVersion
                    v-if="admin?.instance"
                    :instance="admin.instance"
                />
            </template>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
</template>
