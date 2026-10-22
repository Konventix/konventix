<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { onMounted, ref, watch } from 'vue';
import SegmentBar from '@/components/charts/SegmentBar.vue';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { plan as planView, unplaced } from '@/routes/admin/events/seating';

/**
 * Resources' contribution to the Event admin dashboard's
 * `event.admin.dashboard` slot, registered by
 * `ResourcesServiceProvider::registerSlots()` (#92 D3). Fetches its own
 * numbers from `GET /admin/events/{event}/seat-stats`; the Event dashboard
 * never reads Resources data. The card renders nothing without
 * `resources.view-resources` (403) or when the event has no published plan.
 * It links to the organiser's plan view (F3b), which needs the same
 * capability, so the link is exactly as visible as the card.
 */
type SeatFigures = {
    places: number;
    booked: number;
    held: number;
    blocked: number;
    free: number;
};

type PlanSeats = SeatFigures & {
    id: string;
    name: string;
    floorLabel: string | null;
};

type SeatStats = {
    plans: PlanSeats[];
    total: SeatFigures;
    unplaced?: number;
};

const props = defineProps<{
    eventId: string;
    refreshToken?: number;
}>();

const stats = ref<SeatStats | null>(null);
const loading = ref(true);
const hidden = ref(false);

async function load(): Promise<void> {
    loading.value = true;

    try {
        const response = await fetch(
            `/admin/events/${props.eventId}/seat-stats`,
            { headers: { Accept: 'application/json' } },
        );

        hidden.value = response.status === 403;
        stats.value = response.ok ? await response.json() : null;

        if (stats.value && !stats.value.plans.length) {
            hidden.value = true;
        }
    } catch {
        stats.value = null;
    } finally {
        loading.value = false;
    }
}

onMounted(load);
watch(
    () => props.refreshToken,
    () => void load(),
);
</script>

<template>
    <div v-if="!hidden" class="col-span-full flex flex-col gap-4 lg:col-span-1">
        <h2 class="text-lg font-semibold text-text">
            {{ $t('Seats') }}
        </h2>

        <Skeleton v-if="loading" class="h-24 w-full" />

        <template v-else-if="stats">
            <Card v-for="plan in stats.plans" :key="plan.id">
                <CardContent class="flex flex-col gap-3">
                    <div class="flex items-baseline justify-between gap-2">
                        <div class="text-sm font-medium text-text-muted">
                            {{ plan.name
                            }}<template v-if="plan.floorLabel">
                                · {{ plan.floorLabel }}</template
                            >
                        </div>
                        <div
                            class="text-2xl font-semibold text-text tabular-nums"
                            data-test="plan-figure"
                        >
                            {{ plan.booked }} / {{ plan.places }}
                        </div>
                    </div>
                    <SegmentBar
                        :title="$t('Seats') + ' ' + plan.name"
                        :segments="[
                            {
                                label: $t('Booked'),
                                value: plan.booked,
                                color: 'var(--chart-2)',
                            },
                            {
                                label: $t('Held'),
                                value: plan.held,
                                color: 'var(--chart-4)',
                            },
                            {
                                label: $t('Free'),
                                value: plan.free,
                                color: 'var(--chart-3)',
                            },
                        ]"
                    />
                    <p v-if="plan.blocked" class="text-xs text-text-muted">
                        {{
                            $t(':count seats blocked', {
                                count: String(plan.blocked),
                            })
                        }}
                    </p>
                </CardContent>
            </Card>

            <p
                v-if="stats.plans.length > 1"
                class="text-sm text-text-muted"
                data-test="seat-total"
            >
                {{
                    $t('Total: :booked of :places seats booked, :free free', {
                        booked: String(stats.total.booked),
                        places: String(stats.total.places),
                        free: String(stats.total.free),
                    })
                }}
            </p>

            <Link
                :href="planView(props.eventId).url"
                class="text-sm text-text-muted underline underline-offset-4 hover:text-text"
                data-test="plan-view-link"
            >
                {{ $t('Open the plan view') }}
            </Link>

            <Link
                v-if="stats.unplaced"
                :href="unplaced(props.eventId).url"
                class="text-sm text-text-muted underline underline-offset-4 hover:text-text"
                data-test="unplaced-link"
            >
                {{
                    $t(':count without a seat', {
                        count: String(stats.unplaced),
                    })
                }}
            </Link>
        </template>

        <p v-else class="text-sm text-danger">
            {{ $t('Could not load seat stats.') }}
        </p>
    </div>
</template>
