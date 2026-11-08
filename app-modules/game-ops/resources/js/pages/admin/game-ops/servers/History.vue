<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import LineChart from '@/components/charts/LineChart.vue';
import type { ChartPoint } from '@/components/charts/series';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';
import {
    history as serverHistory,
    index as serversIndex,
} from '@/routes/admin/game-ops/servers';
import ServerStatusBadge from '../../../../components/admin/ServerStatusBadge.vue';

/**
 * One catalogue server's status history (#760, D-GOP-24): the current
 * status, the player curve and the outages over a range. Samples are one per
 * minute while the server is polled; a stretch without samples is "nobody
 * was watching", not an outage. Counts only, no names.
 */
type History = Konventix.GameOps.Data.ServerHistoryData;
type Outage = Konventix.GameOps.Data.ServerOutageData;

const props = defineProps<{
    server: { id: string; name: string; host: string; port: number };
    status: Konventix.GameOps.Data.ServerStatusData | null;
    history: History;
    range: string;
    ranges: string[];
}>();

const rangeLabels: Record<string, string> = {
    '6h': trans('6 hours'),
    '24h': trans('24 hours'),
    '7d': trans('7 days'),
    '30d': trans('30 days'),
};

const curve = computed<ChartPoint[]>(() =>
    props.history.points.map((point) => ({
        label: formatDateTime(point.at),
        value: point.players ?? 0,
    })),
);

const outageColumns: ColumnDef<Outage>[] = [
    col.text<Outage>('from', {
        label: trans('From'),
        text: (row) => formatDateTime(row.from),
    }),
    col.text<Outage>('to', {
        label: trans('Until'),
        text: (row) =>
            row.ongoing ? trans('still down') : formatDateTime(row.to),
    }),
    col.number<Outage>('minutes', { label: trans('Minutes') }),
];
</script>

<template>
    <Head :title="$t('History of :name', { name: server.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('History of :name', { name: server.name })"
            :description="`${server.host}:${server.port}`"
        />

        <Link
            :href="serversIndex().url"
            class="self-start text-sm text-text-muted underline underline-offset-4"
        >
            {{ $t('Back to game servers') }}
        </Link>

        <div class="flex flex-wrap items-center gap-3">
            <ServerStatusBadge :status="status" />
            <span v-if="status?.name" class="text-sm text-text-muted">
                {{ status.name }}
            </span>
            <div class="ms-auto flex gap-2">
                <Button
                    v-for="option in ranges"
                    :key="option"
                    as-child
                    :variant="option === range ? 'default' : 'outline'"
                    size="sm"
                >
                    <Link
                        :href="
                            serverHistory(server.id, {
                                query: { range: option },
                            }).url
                        "
                        preserve-scroll
                    >
                        {{ rangeLabels[option] ?? option }}
                    </Link>
                </Button>
            </div>
        </div>

        <dl
            class="grid grid-cols-2 gap-4 sm:grid-cols-4"
            data-test="history-summary"
        >
            <Card>
                <CardHeader>
                    <CardTitle class="text-sm font-medium">
                        {{ $t('Answered') }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-2xl font-semibold">
                    {{
                        history.uptimePercent === null
                            ? '—'
                            : `${history.uptimePercent} %`
                    }}
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle class="text-sm font-medium">
                        {{ $t('Most players') }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-2xl font-semibold">
                    {{ history.peakPlayers ?? '—' }}
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle class="text-sm font-medium">
                        {{ $t('Outages') }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-2xl font-semibold">
                    {{ history.outages.length }}
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle class="text-sm font-medium">
                        {{ $t('Samples') }}
                    </CardTitle>
                </CardHeader>
                <CardContent class="text-2xl font-semibold">
                    {{ history.samples }}
                </CardContent>
            </Card>
        </dl>

        <Card>
            <CardHeader>
                <CardTitle>{{ $t('Players') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <LineChart
                    :points="curve"
                    :title="$t('Players over time')"
                    :value-label="$t('Players')"
                    :label-header="$t('Time')"
                    :empty-text="$t('No samples in this range yet.')"
                    :table-label="$t('Show the data as a table')"
                />
            </CardContent>
        </Card>

        <Card>
            <CardHeader>
                <CardTitle>{{ $t('Outages') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <DataTable
                    data-test="outages-table"
                    :columns="outageColumns"
                    :data="history.outages"
                    :items-label="$t('outages')"
                    :empty="{ message: $t('No outages in this range.') }"
                />
            </CardContent>
        </Card>
    </div>
</template>
