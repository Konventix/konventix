<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { show as showEvent } from '@/routes/admin/events';
import {
    badgeRules,
    checkIn,
    checkpoints,
    devices,
    doorChecks,
    labelStations,
    log,
} from '@/routes/admin/events/entrance';

type Tabs = Konventix.Admission.Data.EntranceTabsData;

/**
 * The Einlass page's shell (entrance PWA design §4, D-ENT-07): header, back
 * link, the tab strip and the tab's own content in the default slot. Every
 * tab page wraps itself in this, so the strip and the header are one thing.
 *
 * `tabs.tabs` is what the user may open, decided on the server; `definitions`
 * is what this build can render. A slug in one and not the other is not
 * shown. A later slice adds its slug to `definitions` with its route.
 */
const props = defineProps<{ tabs: Tabs }>();

const definitions: Record<
    string,
    { label: () => string; href: (eventId: string) => string }
> = {
    'check-in': {
        label: () => trans('Check-in'),
        href: (eventId) => checkIn(eventId).url,
    },
    checkpoints: {
        label: () => trans('Checkpoints'),
        href: (eventId) => checkpoints(eventId).url,
    },
    'door-checks': {
        label: () => trans('Door checks'),
        href: (eventId) => doorChecks(eventId).url,
    },
    devices: {
        label: () => trans('Devices'),
        href: (eventId) => devices(eventId).url,
    },
    'label-stations': {
        label: () => trans('Label stations'),
        href: (eventId) => labelStations(eventId).url,
    },
    'badge-rules': {
        label: () => trans('Badges and labels'),
        href: (eventId) => badgeRules(eventId).url,
    },
    log: {
        label: () => trans('Log'),
        href: (eventId) => log(eventId).url,
    },
};

const items = computed(() =>
    props.tabs.tabs
        .filter((slug) => slug in definitions)
        .map((slug) => ({
            slug,
            label: definitions[slug].label(),
            href: definitions[slug].href(props.tabs.eventId),
            current: slug === props.tabs.current,
        })),
);
</script>

<template>
    <div class="flex flex-col gap-6">
        <AdminPageHeader :title="$t('Entrance')" :description="tabs.eventName">
            <Button as-child variant="outline" size="sm">
                <Link :href="showEvent(tabs.eventId).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('Event') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <nav
            :aria-label="$t('Entrance sections')"
            class="border-b border-border"
        >
            <ul class="flex flex-wrap gap-1">
                <li v-for="item in items" :key="item.slug">
                    <Link
                        :href="item.href"
                        :aria-current="item.current ? 'page' : undefined"
                        :class="[
                            '-mb-px block border-b-2 px-3 py-2 text-sm font-medium',
                            item.current
                                ? 'border-accent text-text'
                                : 'border-transparent text-text-muted hover:text-text',
                        ]"
                    >
                        {{ item.label }}
                    </Link>
                </li>
            </ul>
        </nav>

        <Alert v-if="tabs.notice" data-test="entrance-tabs-notice">
            <AlertDescription>{{ tabs.notice }}</AlertDescription>
        </Alert>

        <slot />
    </div>
</template>
