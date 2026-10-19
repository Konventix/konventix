<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { formatDate } from '@/lib/datetime';
import { index as rosterIndex } from '@/routes/admin/events/staffing';
import { index as staffingIndex } from '@/routes/admin/staffing';

/**
 * The Staffing entry (design §4.5): the events of the console scope's
 * Staffing brands, newest first. Each card opens that event's roster board.
 */
type EventCard = {
    eventId: string;
    name: string | null;
    startsAt: string | null;
    brandName: string | null;
    teams: number;
    /** Published and not cancelled. */
    shifts: number;
};

const props = defineProps<{
    events: EventCard[];
    brands: { id: string; name: string }[];
    filters: { brand: string | null };
}>();

const selection = useConsoleSelection();

const { filters, setFilter, navigate } = useDataTable(
    () => staffingIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

// D-SEL-01: the brand filter defaults to the console selection.
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
        table: { filters, setFilter, navigate },
        selection,
        echoed: () => props.filters,
        brands: () => props.brands,
        events: null,
        labels: {
            brands: trans('Brands'),
            events: trans('Events'),
            allBrands: trans('All brands'),
            allEvents: trans('All events'),
        },
    });
</script>

<template>
    <Head :title="$t('Staffing')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Staffing')"
            :description="
                $t('Pick an event to plan its teams, shifts and crew.')
            "
        />

        <DataTableToolbar
            :show-search="false"
            :show-per-page="false"
            :filters="selectionDefs"
            :chips="chips"
            @update:filter="onFilterChange"
            @reset="onReset"
        />

        <p
            v-if="props.events.length === 0"
            class="text-sm text-text-muted"
            data-test="staffing-empty"
        >
            {{ $t('No events yet.') }}
        </p>

        <ul
            v-else
            class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3"
            data-test="staffing-events"
        >
            <li v-for="event in props.events" :key="event.eventId">
                <Link
                    :href="rosterIndex(event.eventId).url"
                    class="flex h-full flex-col gap-2 rounded-lg border border-border bg-surface p-4 transition hover:border-accent"
                >
                    <span class="font-medium">
                        {{ event.name ?? $t('Untitled event') }}
                    </span>
                    <span class="text-sm text-text-muted">
                        {{ formatDate(event.startsAt) || '—' }}
                        <template v-if="event.brandName">
                            · {{ event.brandName }}
                        </template>
                    </span>
                    <span class="text-sm text-text-muted">
                        {{
                            $t(':teams teams · :shifts published shifts', {
                                teams: String(event.teams),
                                shifts: String(event.shifts),
                            })
                        }}
                    </span>
                </Link>
            </li>
        </ul>
    </div>
</template>
