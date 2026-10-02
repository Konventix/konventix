<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminSelectionBar from '@/components/admin/AdminSelectionBar.vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { show as showEvent } from '@/routes/admin/events';
import type { BreadcrumbItem } from '@/types';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

// Messaging's bell (ADR-0041 point 6), resolved through the module
// component registry so the shell holds no module import — a build without
// the messaging module simply renders no bell.
const NotificationBell = resolveRegisteredComponent(
    'messaging/NotificationBell',
);

/**
 * The console's own live pill (#342), one per event any of the operator's
 * brands has `running` right now — the brand-side equivalent is
 * `AppTopbar.vue`'s `livePill`, for a single admitted participant's own
 * event. Several at once is expected to stay rare (operator decision
 * 2026-09-24), so unlike the brief's original sketch there is no ">3
 * collapses to a count" behaviour here: the header just wraps.
 */
const selection = useConsoleSelection();
const runningEvents = computed(() => selection.value?.running ?? []);
</script>

<template>
    <header
        class="flex min-h-16 shrink-0 flex-wrap items-center gap-2 border-b border-sidebar-border/70 px-6 py-2 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:min-h-12 md:px-4"
    >
        <div class="flex items-center gap-2">
            <SidebarTrigger class="-ml-1" />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumbs :breadcrumbs="breadcrumbs" />
            </template>
        </div>
        <!-- Below md the group dissolves so the pills and bell share the first
             row and the selection bar takes its own row (order-last). -->
        <div
            class="contents md:ml-auto md:flex md:flex-wrap md:items-center md:gap-2"
        >
            <div
                class="ml-auto flex min-w-0 flex-wrap items-center gap-2 md:ml-0"
            >
                <Link
                    v-for="event in runningEvents"
                    :key="event.id"
                    :href="showEvent(event.id).url"
                    :data-test="`live-pill-${event.id}`"
                    class="inline-flex items-center gap-2 rounded-full border border-accent/40 bg-accent/10 px-3 py-1 text-sm font-medium text-text hover:bg-accent/20"
                >
                    <span
                        class="size-2 shrink-0 rounded-full bg-success"
                        aria-hidden="true"
                    />
                    <span class="max-w-[8rem] truncate sm:max-w-[12rem]">{{
                        trans('Live: :name', { name: event.name })
                    }}</span>
                </Link>
            </div>
            <AdminSelectionBar />
            <component
                :is="NotificationBell"
                v-if="NotificationBell"
                shell="console"
            />
        </div>
    </header>
</template>
