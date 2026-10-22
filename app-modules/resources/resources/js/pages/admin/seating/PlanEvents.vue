<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { plan as planRoute } from '@/routes/admin/events/seating';

/**
 * The plan view's event chooser (D-RES-04): where the "Plan view" entry lands
 * when the console has no event selected — the events that have a published
 * plan, each a link to that event's plan view. With an event selected the
 * entry goes straight there.
 */
defineProps<{
    events: Konventix.Resources.Data.PlanViewEventData[];
}>();
</script>

<template>
    <Head :title="$t('Plan view')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Plan view')"
            :description="$t('Choose an event to see its seat plan.')"
        />

        <p
            v-if="events.length === 0"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('No event has a published seat plan yet.') }}
        </p>

        <ul v-else class="flex flex-col gap-2" data-test="plan-events">
            <li v-for="event in events" :key="event.id">
                <Link
                    :href="planRoute(event.id).url"
                    class="inline-flex min-h-11 items-center gap-2 text-base text-text underline underline-offset-4 hover:text-accent"
                >
                    {{ event.name }}
                </Link>
                <span class="ml-2 text-sm text-text-muted">
                    <template v-if="event.brandName"
                        >{{ event.brandName }} ·
                    </template>
                    {{
                        $tChoice(
                            '{1} :count plan|[2,*] :count plans',
                            event.plans,
                        )
                    }}
                </span>
            </li>
        </ul>
    </div>
</template>
