<script setup lang="ts">
/**
 * Operator console shell (ADR-0029). Navigation comes from the Platform
 * registry via the shared `admin` prop — modules contribute entries, this
 * layout knows none of them. Built on the same shadcn sidebar primitives as
 * the brand-facing shell (AppSidebarLayout): per-module collapsible groups, a
 * live search filter and pinned favorites live in `AdminSidebar`, ported
 * concept from LanCore's AppSidebar/NavFavorites/CollapsibleSidebarGroup.
 */
import { usePage } from '@inertiajs/vue3';
import { defineAsyncComponent, ref, watch } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import AppContent from '@/components/AppContent.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import ConfirmHost from '@/components/ConfirmHost.vue';
import EnvironmentRibbon from '@/components/EnvironmentRibbon.vue';
import RouteAnnouncer from '@/components/RouteAnnouncer.vue';
import SkipToContent from '@/components/SkipToContent.vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import { Toaster } from '@/components/ui/sonner';
import { useConsoleShortcuts } from '@/composables/useConsoleShortcuts';
import { useCookieSettingsDialog } from '@/composables/useCookieSettingsDialog';
import { useSearchPalette } from '@/composables/useSearchPalette';
import { useShortcutHelp } from '@/composables/useShortcutHelp';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { FEEDBACK_CLEARANCE_CLASS, toasterOffsets } from '@/lib/toasterOffset';
import type { BreadcrumbItem } from '@/types';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

const isOpen = usePage().props.sidebarOpen;

// The search palette (#677) is loaded the first time something opens it, so the
// console's shell chunk does not carry it for the many visits that never search.
const SearchPalette = defineAsyncComponent(
    () => import('@/components/admin/search/SearchPalette.vue'),
);
const searchPalette = useSearchPalette();
const paletteWanted = ref(false);

watch(
    searchPalette.isOpen,
    (open) => {
        if (open) {
            paletteWanted.value = true;
        }
    },
    { immediate: true },
);

// Keyboard shortcuts (#677, D-SRC-12): `?`, `/`, `s`, `g` + letter, Ctrl/Cmd+K.
// Installed here and nowhere else, so brand pages and the door app have none.
useConsoleShortcuts();

// The list of them opens on `?` or from the sidebar, and loads then, like the palette.
const KeyboardShortcutsDialog = defineAsyncComponent(
    () => import('@/components/admin/KeyboardShortcutsDialog.vue'),
);
const shortcutHelp = useShortcutHelp();
const helpWanted = ref(false);

watch(
    shortcutHelp.isOpen,
    (open) => {
        if (open) {
            helpWanted.value = true;
        }
    },
    { immediate: true },
);

// The console's own way to withdraw functional storage (WP194 §3.6): the
// only host where `sidebar_state` is written, so it is the only host that
// needs a way to say "stop remembering that too" without leaving for a
// brand page. Rendered only when the dialog shipped — same skip the footer
// already uses for a not-yet-built dialog behind a footer entry.
const cookieSettings = useCookieSettingsDialog();
const cookieSettingsDialog = resolveRegisteredComponent(
    'platform/dialogs/cookie-settings',
);

// Support's floating report button (ADR-0063, #88). The console carries it
// too — that is the whole reason Support is not gateable: a per-brand gate
// reads "no brand in context" as inactive, and this host has none.
const supportLauncher = resolveRegisteredComponent('support/SupportLauncher');
</script>

<template>
    <SidebarProvider :default-open="isOpen">
        <SkipToContent />
        <RouteAnnouncer />
        <EnvironmentRibbon />
        <AdminSidebar />
        <AppContent variant="sidebar" class="overflow-x-hidden">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <!-- Room at the end for the feedback button, which floats over it (#761). -->
            <div
                class="flex-1 p-6 lg:p-8"
                :class="supportLauncher ? FEEDBACK_CLEARANCE_CLASS : ''"
            >
                <slot />
            </div>
        </AppContent>
        <!-- Clears the feedback button while it is mounted (#319). -->
        <Toaster v-bind="toasterOffsets(supportLauncher !== null)" />
        <ConfirmHost />
        <SearchPalette v-if="paletteWanted" />
        <KeyboardShortcutsDialog v-if="helpWanted" />
        <component
            :is="cookieSettingsDialog"
            v-if="cookieSettingsDialog"
            :open="cookieSettings.isOpen.value"
            @close="cookieSettings.close()"
        />
        <component :is="supportLauncher" v-if="supportLauncher" />
    </SidebarProvider>
</template>
