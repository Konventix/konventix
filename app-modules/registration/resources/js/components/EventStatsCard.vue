<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import StatCard from '@/components/admin/StatCard.vue';
import LineChart from '@/components/charts/LineChart.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableLink,
    TableNumber,
    TableRow,
} from '@/components/ui/table';
import { formatCalendarDate } from '@/lib/datetime';
import { index as typesIndex } from '@/routes/admin/registration-types';
import { offerBadge } from '../lib/offerStatus';
import { rowTicketFiguresText } from '../lib/rowTicketFigures';

/**
 * Registration's contribution to the Event admin dashboard's
 * `event.admin.dashboard` slot, registered by
 * `RegistrationServiceProvider::registerSlots()`. Fetches its own numbers
 * from Registration's own admin endpoint (`GET
 * /admin/events/{event}/registration-stats`) — the Event dashboard
 * controller never queries Registration's models (no cross-module Eloquent
 * imports).
 */
type RegistrationTypeRow = {
    id: string;
    name: string;
    sold: number;
    capacity: number | null;
    remaining: number | null;
    offer: 'offered' | 'not_yet' | 'ended' | 'link' | 'invite';
    salesStart: string | null;
    editUrl: string;
    /** A row ticket type's rows, people and seats (#611); `sold` is its seats. */
    row: Konventix.Registration.Data.RowTicketFiguresData | null;
};

type RegistrationStats = {
    brandId: string | null;
    counts: Record<string, number>;
    salesCurve: {
        timezone: string;
        days: { date: string; count: number; total: number }[];
    };
    types: RegistrationTypeRow[];
};

const props = defineProps<{
    eventId: string;
    refreshToken?: number;
}>();

const stats = ref<RegistrationStats | null>(null);

// The brand rides along so the links never lean on the session selection.
const manageUrl = computed(
    () =>
        typesIndex({
            query: {
                event: props.eventId,
                ...(stats.value?.brandId ? { brand: stats.value.brandId } : {}),
            },
        }).url,
);
const createUrl = computed(
    () =>
        typesIndex({
            query: {
                event: props.eventId,
                ...(stats.value?.brandId ? { brand: stats.value.brandId } : {}),
                create: '1',
            },
        }).url,
);
const loading = ref(true);

// Dates arrive as brand-timezone calendar days; `formatCalendarDate` keeps
// them as plain days so the viewer's own zone cannot shift them.
const curvePoints = computed(() =>
    (stats.value?.salesCurve?.days ?? []).map((day) => ({
        label: formatCalendarDate(day.date, { day: 'numeric', month: 'short' }),
        value: day.total,
    })),
);

async function load(): Promise<void> {
    loading.value = true;

    try {
        const response = await fetch(
            `/admin/events/${props.eventId}/registration-stats`,
            { headers: { Accept: 'application/json' } },
        );

        stats.value = response.ok ? await response.json() : null;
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
    <div class="col-span-full flex flex-col gap-4 lg:col-span-2">
        <h2 class="text-lg font-semibold text-text">
            {{ $t('Registrations') }}
        </h2>

        <div v-if="loading" class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <Skeleton v-for="i in 4" :key="i" class="h-24 w-full" />
        </div>

        <template v-else-if="stats">
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <StatCard
                    :title="$t('Confirmed')"
                    :value="stats.counts.confirmed ?? 0"
                />
                <StatCard
                    :title="$t('Submitted')"
                    :value="stats.counts.submitted ?? 0"
                />
                <StatCard
                    :title="$t('Approved')"
                    :value="stats.counts.approved ?? 0"
                />
                <StatCard
                    :title="$t('Cancelled / Rejected')"
                    :value="
                        (stats.counts.cancelled ?? 0) +
                        (stats.counts.rejected ?? 0)
                    "
                />
            </div>

            <section class="flex flex-col gap-2">
                <h3 class="text-sm font-medium text-text">
                    {{ $t('Sales since the start') }}
                </h3>
                <LineChart
                    :points="curvePoints"
                    :title="$t('Confirmed tickets, cumulative')"
                    :value-label="$t('Confirmed')"
                    :label-header="$t('Date')"
                    :empty-text="$t('No confirmed registrations yet.')"
                    :table-label="$t('Show as table')"
                />
            </section>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <Button as-child size="sm" variant="outline">
                    <Link :href="manageUrl">{{ $t('Manage') }}</Link>
                </Button>
                <Button as-child size="sm">
                    <Link :href="createUrl">{{
                        $t('New registration type')
                    }}</Link>
                </Button>
            </div>

            <Table sticky-first>
                <TableHeader>
                    <TableRow>
                        <TableHead>{{ $t('Registration type') }}</TableHead>
                        <TableHead align="right">{{ $t('Sold') }}</TableHead>
                        <TableHead align="right">{{ $t('Quota') }}</TableHead>
                        <TableHead align="right">{{
                            $t('Remaining')
                        }}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <template v-if="stats.types.length">
                        <TableRow v-for="type in stats.types" :key="type.id">
                            <TableCell>
                                <span class="flex flex-wrap items-center gap-2">
                                    <TableLink
                                        variant="primary"
                                        :href="type.editUrl"
                                        >{{ type.name }}</TableLink
                                    >
                                    <Badge
                                        v-if="
                                            offerBadge(
                                                type.offer,
                                                type.salesStart,
                                            )
                                        "
                                        :variant="
                                            offerBadge(
                                                type.offer,
                                                type.salesStart,
                                            )!.variant
                                        "
                                        >{{
                                            offerBadge(
                                                type.offer,
                                                type.salesStart,
                                            )!.text
                                        }}</Badge
                                    >
                                </span>
                                <span
                                    v-if="type.row"
                                    class="block text-xs text-text-muted"
                                    data-test="row-ticket-figures"
                                    >{{ rowTicketFiguresText(type.row) }}</span
                                >
                            </TableCell>
                            <TableCell align="right">
                                <TableNumber :value="type.sold" />
                            </TableCell>
                            <TableCell align="right">
                                <TableNumber :value="type.capacity" />
                            </TableCell>
                            <TableCell align="right">
                                <TableNumber :value="type.remaining" />
                            </TableCell>
                        </TableRow>
                    </template>
                    <TableEmpty
                        v-else
                        :colspan="4"
                        :message="$t('No registration types yet.')"
                        :action="{
                            label: $t('New registration type'),
                            href: createUrl,
                        }"
                    />
                </TableBody>
            </Table>
        </template>

        <p v-else class="text-sm text-danger">
            {{ $t('Could not load registration stats.') }}
        </p>
    </div>
</template>
