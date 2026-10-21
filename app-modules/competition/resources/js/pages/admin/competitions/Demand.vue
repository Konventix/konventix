<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    entrants as competitionEntrants,
    index as competitionsIndex,
} from '@/routes/admin/competitions';
import { exportMethod as exportEntrants } from '@/routes/admin/competitions/entrants';
import { consoleStatusLabel } from '../../../components/public/labels';

/**
 * How much demand an event's tournaments have drawn (D-CMP-45).
 *
 * Pre-signup is a binding entry, so these are the numbers the organizers plan
 * halls, servers and brackets with before the doors open: entries that stand,
 * entries that are still short and hold their slot all the same (§5.4), the
 * people behind them, how many say they would play, and how full the limit
 * is. The CSV per competition is for planning outside the console.
 *
 * "Utilisation" is slot holders against the limit and may pass 100 %: the
 * limit is soft. Console copy is English; a state is never told by colour
 * alone, the word is always there.
 */
type DemandRow = Konventix.Competition.Data.CompetitionDemandRowData;

const props = defineProps<{
    event: { id: string; name: string };
    competitions: DemandRow[];
    /** Distinct across the event: a person in two competitions counts once. */
    totals: { players: number; interested: number };
}>();

const entries = computed(() => ({
    complete: props.competitions.reduce(
        (sum, row) => sum + row.entriesComplete,
        0,
    ),
    incomplete: props.competitions.reduce(
        (sum, row) => sum + row.entriesIncomplete,
        0,
    ),
}));

/** A state is never told by colour alone — the word is always there too. */
const statusVariants: Record<string, BadgeVariants['variant']> = {
    draft: 'outline',
    published: 'secondary',
    signup_closed: 'secondary',
    running: 'default',
    finished: 'outline',
    cancelled: 'destructive',
};

function utilisationText(row: DemandRow): string {
    if (row.maxEntrants === null || row.utilisation === null) {
        return trans(':held entries, no limit', {
            held: String(row.entriesComplete + row.entriesIncomplete),
        });
    }

    return trans(':held of :max (:percent%)', {
        held: String(row.entriesComplete + row.entriesIncomplete),
        max: String(row.maxEntrants),
        percent: String(row.utilisation),
    });
}

const columns: ColumnDef<DemandRow>[] = [
    col.primary<DemandRow>('name', {
        label: trans('Competition'),
        href: (row) => competitionEntrants(row.id),
        sub: (row) => row.disciplineName,
    }),
    col.badge<DemandRow>('status', {
        label: trans('Status'),
        variant: (row) => statusVariants[row.status] ?? 'outline',
        text: (row) => consoleStatusLabel(row.status),
    }),
    col.number<DemandRow>('entriesComplete', {
        label: trans('Complete entries'),
    }),
    col.number<DemandRow>('entriesIncomplete', {
        label: trans('Incomplete entries'),
    }),
    col.number<DemandRow>('players', { label: trans('Players') }),
    col.number<DemandRow>('interested', { label: trans('Interested') }),
    col.custom<DemandRow>('utilisation', {
        label: trans('Limit used'),
        cell: (row) => utilisationText(row),
    }),
    col.date<DemandRow>('signupClosesAt', { label: trans('Signup closes') }),
    col.link<DemandRow>('id', {
        label: trans('Export'),
        href: (row) => exportEntrants(row.id).url,
        text: (row) => trans('Download CSV of :name', { name: row.name }),
        external: true,
    }),
];
</script>

<template>
    <Head :title="$t('Competition demand')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Competition demand')"
            :description="
                $t(
                    'What :event has drawn so far: entries, players and interest per competition',
                    { event: event.name },
                )
            "
        >
            <Button variant="outline" as-child>
                <Link :href="competitionsIndex().url">
                    {{ $t('Competitions') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <dl
            class="grid grid-cols-2 gap-4 sm:grid-cols-4"
            data-test="demand-totals"
        >
            <div class="flex flex-col gap-1">
                <dt class="text-xs text-text-muted">
                    {{ $t('Complete entries') }}
                </dt>
                <dd class="text-2xl font-semibold text-text tabular-nums">
                    {{ entries.complete }}
                </dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="text-xs text-text-muted">
                    {{ $t('Incomplete entries') }}
                </dt>
                <dd class="text-2xl font-semibold text-text tabular-nums">
                    {{ entries.incomplete }}
                </dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="text-xs text-text-muted">{{ $t('Players') }}</dt>
                <dd class="text-2xl font-semibold text-text tabular-nums">
                    {{ totals.players }}
                </dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="text-xs text-text-muted">{{ $t('Interested') }}</dt>
                <dd class="text-2xl font-semibold text-text tabular-nums">
                    {{ totals.interested }}
                </dd>
            </div>
        </dl>

        <DataTable
            data-test="demand-table"
            :columns="columns"
            :data="competitions"
            :items-label="$t('competitions')"
            :empty="{
                message: $t('This event has no competitions yet.'),
            }"
        />
    </div>
</template>
