<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime, formatTime } from '@/lib/datetime';
import { index as sessionsIndex } from '@/routes/admin/game-ops/sessions';
import ServerStatusBadge from '../../../../components/admin/ServerStatusBadge.vue';
import SessionActions from '../../../../components/admin/SessionActions.vue';
import {
    deploymentStateLabel,
    failureReasonLabel,
    providerLabel,
    sessionStateLabel,
    sessionStateVariant,
} from '../../../../lib/labels';

/**
 * One GameOps session (spec §11): what was announced, whether every player
 * can join (Steam coverage), what TMT2 reported, every server the match
 * used, and the desk's buttons. Refreshes every 15 seconds while visible.
 */
type Session = Konventix.GameOps.Data.SessionDetailData;
type DeploymentRow = Konventix.GameOps.Data.DeploymentRowData;

defineProps<{
    session: Session;
    live: boolean;
    can: {
        start: boolean;
        retry: boolean;
        manualServer: boolean;
        configureAnyway: boolean;
        release: boolean;
        abandon: boolean;
    };
    staticServers: Konventix.GameOps.Data.StaticServerOptionData[];
}>();

usePoll(
    15_000,
    { only: ['session', 'can', 'live', 'staticServers'] },
    { keepAlive: false },
);

function formatWhen(value: string | null): string {
    return value === null ? '—' : formatDateTime(value);
}

const deploymentColumns: ColumnDef<DeploymentRow>[] = [
    col.number<DeploymentRow>('attempt', { label: trans('Attempt') }),
    col.text<DeploymentRow>('provider', {
        label: trans('Server'),
        text: (row) => providerLabel(row.provider),
    }),
    col.text<DeploymentRow>('state', {
        label: trans('State'),
        text: (row) => deploymentStateLabel(row.state),
    }),
    col.text<DeploymentRow>('leaseId', {
        label: trans('Lease'),
        mono: true,
        text: (row) => row.leaseId ?? '—',
    }),
    col.text<DeploymentRow>('endpoint', {
        label: trans('Address'),
        mono: true,
        text: (row) => row.endpoint ?? '—',
    }),
    col.custom<DeploymentRow>('status', {
        label: trans('Status'),
        cell: (row) => h(ServerStatusBadge, { status: row.status }),
    }),
    col.date<DeploymentRow>('expiresAt', { label: trans('Server until') }),
    col.date<DeploymentRow>('releasedAt', { label: trans('Released') }),
    col.text<DeploymentRow>('failureDetail', {
        label: trans('Note'),
        muted: true,
        text: (row) => row.failureDetail ?? '—',
    }),
];
</script>

<template>
    <Head :title="session.label" />

    <div class="flex flex-col gap-6">
        <Link
            :href="sessionsIndex().url"
            class="text-sm text-text-muted hover:underline"
        >
            {{ $t('All game sessions') }}
        </Link>

        <AdminPageHeader
            :title="session.label"
            :description="
                [session.gameLabel, session.eventName]
                    .filter(Boolean)
                    .join(' · ')
            "
        />

        <div class="flex flex-wrap items-center gap-3">
            <Link
                v-if="session.deskUrl"
                :href="session.deskUrl"
                class="text-sm font-medium text-accent underline underline-offset-4"
                data-test="session-desk-link"
            >
                {{ $t('Open the match on the desk') }}
            </Link>
            <Badge :variant="sessionStateVariant(session.state)">
                {{ sessionStateLabel(session.state) }}
            </Badge>
            <Badge v-if="session.unhealthySince" variant="destructive">
                {{
                    $t('No sign from TMT2 since :time', {
                        time: formatWhen(session.lastHandlerSeenAt),
                    })
                }}
            </Badge>
            <span v-if="session.failureReason" class="text-sm">
                {{ failureReasonLabel(session.failureReason) }}
                <span v-if="session.failureDetail" class="text-text-muted">
                    — {{ session.failureDetail }}
                </span>
            </span>
        </div>

        <p
            v-if="session.tooLateForAutomaticStart"
            role="status"
            class="text-sm text-warning"
            data-test="too-late"
        >
            {{ $t('Too late for automatic start') }}
            <span class="text-text-muted">
                —
                {{ $t('Start the server by hand if the match is still on.') }}
            </span>
        </p>

        <div
            v-if="session.serverEndsAt"
            class="grid gap-1 text-sm"
            data-test="server-time"
        >
            <span>
                {{
                    $t('Server time ends at :time', {
                        time: formatTime(session.serverEndsAt),
                    })
                }}
            </span>
            <span
                v-if="session.serverTimeCapped"
                role="status"
                class="text-warning"
                data-test="server-time-cap"
            >
                {{ $t("Server time can't be extended further") }}
            </span>
        </div>

        <SessionActions
            :session-id="session.id"
            :live="live"
            :can="can"
            :static-servers="staticServers"
        />

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <Card class="min-w-0">
                <CardHeader>
                    <CardTitle>{{ $t('Sides') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <ul class="grid gap-2" data-test="session-sides">
                        <li
                            v-for="side in session.sides"
                            :key="side.entrantId"
                            class="flex items-center justify-between gap-4"
                        >
                            <span class="font-medium">{{ side.name }}</span>
                            <span
                                :class="
                                    side.linked < side.members
                                        ? 'text-warning'
                                        : 'text-text-muted'
                                "
                            >
                                {{
                                    $t(':linked/:members with Steam linked', {
                                        linked: String(side.linked),
                                        members: String(side.members),
                                    })
                                }}
                            </span>
                        </li>
                    </ul>
                </CardContent>
            </Card>

            <Card class="min-w-0">
                <CardHeader>
                    <CardTitle>{{ $t('Timeline') }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <dl
                        class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm"
                    >
                        <dt class="text-text-muted">{{ $t('Scheduled') }}</dt>
                        <dd>{{ formatWhen(session.scheduledAt) }}</dd>
                        <dt class="text-text-muted">{{ $t('Live since') }}</dt>
                        <dd>{{ formatWhen(session.liveAt) }}</dd>
                        <dt class="text-text-muted">
                            {{ $t('Last sign from TMT2') }}
                        </dt>
                        <dd>{{ formatWhen(session.lastHandlerSeenAt) }}</dd>
                        <dt class="text-text-muted">{{ $t('Ended') }}</dt>
                        <dd>{{ formatWhen(session.endedAt) }}</dd>
                        <dt class="text-text-muted">{{ $t('Attempt') }}</dt>
                        <dd>{{ session.attempt }}</dd>
                        <dt class="text-text-muted">{{ $t('Best of') }}</dt>
                        <dd>{{ session.bestOf }}</dd>
                        <dt class="text-text-muted">{{ $t('Map pool') }}</dt>
                        <dd class="font-mono">
                            {{ session.mapPool.join(', ') || '—' }}
                        </dd>
                    </dl>
                </CardContent>
            </Card>
        </div>

        <Card v-if="session.maps.length > 0 || session.lateReports > 0">
            <CardHeader>
                <CardTitle>{{ $t('Reported by TMT2') }}</CardTitle>
            </CardHeader>
            <CardContent class="grid gap-2 text-sm">
                <ul class="grid gap-1">
                    <li
                        v-for="(map, index) in session.maps"
                        :key="index"
                        class="flex gap-3"
                    >
                        <span class="font-mono">{{ map.name }}</span>
                        <span>
                            {{
                                session.sides
                                    .map(
                                        (side) =>
                                            `${side.name} ${map.scores[side.entrantId] ?? 0}`,
                                    )
                                    .join(' : ')
                            }}
                        </span>
                    </li>
                </ul>
                <p
                    v-for="(late, index) in session.lateResults"
                    :key="`late-${index}`"
                    data-test="late-result"
                >
                    {{
                        $t('Result reported late (:at), not recorded: :score', {
                            at: formatTime(late.occurredAt),
                            score: session.sides
                                .map(
                                    (side) =>
                                        `${side.name} ${late.scores[side.entrantId] ?? 0}`,
                                )
                                .join(' : '),
                        })
                    }}
                </p>
                <p v-if="session.lateReports > 0" class="text-text-muted">
                    {{
                        $t(
                            ':count reports arrived after the session had ended and changed nothing.',
                            { count: String(session.lateReports) },
                        )
                    }}
                </p>
            </CardContent>
        </Card>

        <section class="grid grid-cols-1 gap-2">
            <h2 class="text-lg font-semibold">{{ $t('Servers') }}</h2>
            <DataTable
                data-test="session-deployments"
                :columns="deploymentColumns"
                :data="session.deployments"
                :empty="{
                    message: $t(
                        'No server yet. One is leased shortly before the match.',
                    ),
                }"
            />
        </section>
    </div>
</template>
