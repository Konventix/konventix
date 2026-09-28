<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { formatDate } from '@/lib/datetime';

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
}>();

// Task 6 adds the roster route; switch to its Wayfinder helper then.
function rosterUrl(eventId: string): string {
    return `/admin/events/${eventId}/staffing`;
}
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

        <p
            v-if="props.events.length === 0"
            class="text-sm text-text-muted"
            data-test="staffing-empty"
        >
            {{ $t('No events yet.') }}
        </p>

        <ul
            v-else
            class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
            data-test="staffing-events"
        >
            <li v-for="event in props.events" :key="event.eventId">
                <Link
                    :href="rosterUrl(event.eventId)"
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
