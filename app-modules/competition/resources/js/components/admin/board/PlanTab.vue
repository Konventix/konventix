<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    formatEventDateTime,
    toInstant,
    toLocalDateTimeInput,
} from '@/lib/datetime';
import {
    plan as planRoute,
    scheduleRound,
} from '@/routes/admin/competition-stages';
import { roundLabel } from '../desk/matchLabel';

/**
 * The Plan tab (board design §7.4): the block's numbers, the per-round table
 * with overrides and a reset per row, and "Apply plan to round" — the only
 * path from the plan into `scheduled_at` and therefore into `MatchScheduled`
 * (§8.4 point 2). A round spanning several stored brackets (a group stage)
 * is scheduled once per bracket.
 */
type Block = Konventix.Competition.Data.BoardBlockData;
type Round = Konventix.Competition.Data.BoardRoundData;
// local-type: one round's override fields as the form edits them; form state.
type Override = { turnaround: number | null; reserve: number | null };

const props = defineProps<{
    block: Block;
    zone: string | null;
    canManage: boolean;
}>();

const stored = (
    Array.isArray(props.block.plan.roundOverrides)
        ? {}
        : props.block.plan.roundOverrides
) as Record<string, { turnaround?: number; reserve?: number }>;

const form = useForm({
    plannedStartsAt: toLocalDateTimeInput(props.block.plan.plannedStartsAt),
    turnaroundMinutes: props.block.plan.turnaroundMinutes,
    reserveMinutes: props.block.plan.reserveMinutes,
    entrantCountOverride: props.block.plan.entrantCountOverride,
    leaderboardMinutes: props.block.plan.leaderboardMinutes,
    calibrate: props.block.plan.calibrate,
    notes: props.block.plan.notes ?? '',
    roundOverrides: Object.fromEntries(
        props.block.rounds.map((round) => [
            round.key,
            {
                turnaround: stored[round.key]?.turnaround ?? null,
                reserve: stored[round.key]?.reserve ?? null,
            },
        ]),
    ) as Record<string, Override>,
});

useUnsavedChanges(() => form.isDirty);

function save(): void {
    form.transform((data) => ({
        ...data,
        plannedStartsAt:
            data.plannedStartsAt === ''
                ? null
                : toInstant(data.plannedStartsAt),
        notes: data.notes === '' ? null : data.notes,
    })).put(planRoute(props.block.stageId).url, { preserveScroll: true });
}

function reset(key: string): void {
    form.roundOverrides[key] = { turnaround: null, reserve: null };
}

function apply(round: Round, which: 'planned' | 'projected'): void {
    const at =
        which === 'planned' ? round.plannedStartsAt : round.projectedStartsAt;

    for (const bracket of round.brackets) {
        router.post(
            scheduleRound(props.block.stageId).url,
            { bracket, round: round.round, scheduledAt: at },
            { preserveScroll: true, async: true },
        );
    }
}

// Named with the shared helper's prefix (DateTimeRenderingTest): a wrapper
// around `formatEventDateTime()` is recognised as safe only when its own name
// says so too.
const formatRoundTime = (iso: string | null): string =>
    formatEventDateTime(iso, props.zone, {
        dateStyle: undefined,
        timeStyle: undefined,
        hour: '2-digit',
        minute: '2-digit',
        weekday: 'short',
    });
</script>

<template>
    <form class="flex flex-col gap-4" novalidate @submit.prevent="save">
        <div class="grid gap-3 md:grid-cols-3">
            <DateTimeField
                id="plan-starts"
                v-model="form.plannedStartsAt"
                :label="$t('Planned start')"
                :hint="
                    $t(
                        'Empty follows the stage before, or the competition start.',
                    )
                "
                :error="form.errors.plannedStartsAt"
                :disabled="!props.canManage"
            />
            <div class="flex flex-col gap-1">
                <Label for="plan-turnaround">{{
                    $t('Turnaround per round (min)')
                }}</Label>
                <Input
                    id="plan-turnaround"
                    v-model.number="form.turnaroundMinutes"
                    type="number"
                    min="5"
                    :disabled="!props.canManage"
                />
                <InputError :message="form.errors.turnaroundMinutes" />
            </div>
            <div class="flex flex-col gap-1">
                <Label for="plan-reserve">{{
                    $t('Reserve per round (min)')
                }}</Label>
                <Input
                    id="plan-reserve"
                    v-model.number="form.reserveMinutes"
                    type="number"
                    min="0"
                    :disabled="!props.canManage"
                />
                <InputError :message="form.errors.reserveMinutes" />
            </div>
            <div class="flex flex-col gap-1">
                <Label for="plan-entrants">{{
                    $t('Entrants (estimate)')
                }}</Label>
                <Input
                    id="plan-entrants"
                    v-model.number="form.entrantCountOverride"
                    type="number"
                    min="2"
                    :placeholder="String(props.block.entrantCount)"
                    :disabled="!props.canManage"
                />
            </div>
            <div v-if="props.block.isLeaderboard" class="flex flex-col gap-1">
                <Label for="plan-leaderboard">{{
                    $t('Leaderboard duration (min)')
                }}</Label>
                <Input
                    id="plan-leaderboard"
                    v-model.number="form.leaderboardMinutes"
                    type="number"
                    min="5"
                    :disabled="!props.canManage"
                />
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="form.calibrate"
                    type="checkbox"
                    :disabled="!props.canManage"
                />
                {{
                    $t('Calibrate from results (factor :factor)', {
                        factor: props.block.calibration.toFixed(2),
                    })
                }}
            </label>
        </div>

        <div v-if="!props.block.isLeaderboard" class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-text-muted">
                        <th scope="col">{{ $t('Round') }}</th>
                        <th scope="col">{{ $t('Matches') }}</th>
                        <th scope="col">{{ $t('Maps') }}</th>
                        <th scope="col">{{ $t('Play time') }}</th>
                        <th scope="col">{{ $t('Turnaround') }}</th>
                        <th scope="col">{{ $t('Reserve') }}</th>
                        <th scope="col">{{ $t('Planned') }}</th>
                        <th scope="col">{{ $t('Projected') }}</th>
                        <th scope="col">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="round in props.block.rounds"
                        :key="round.key"
                        class="border-t border-border"
                    >
                        <td>{{ roundLabel(round.bracket, round.round) }}</td>
                        <td>{{ round.matches }}</td>
                        <td>
                            {{
                                (round.matches * round.expectedMaps).toFixed(1)
                            }}
                        </td>
                        <td>{{ round.playMinutes }}</td>
                        <td>
                            <Input
                                v-model.number="
                                    form.roundOverrides[round.key].turnaround
                                "
                                type="number"
                                class="w-20"
                                :placeholder="String(round.turnaround)"
                                :aria-label="$t('Turnaround')"
                                :disabled="!props.canManage"
                            />
                        </td>
                        <td>
                            <Input
                                v-model.number="
                                    form.roundOverrides[round.key].reserve
                                "
                                type="number"
                                class="w-20"
                                :placeholder="String(round.reserve)"
                                :aria-label="$t('Reserve')"
                                :disabled="!props.canManage"
                            />
                        </td>
                        <td>
                            {{ formatRoundTime(round.plannedStartsAt) }} –
                            {{ formatRoundTime(round.plannedEndsAt) }}
                        </td>
                        <td>
                            {{ formatRoundTime(round.projectedStartsAt) }} –
                            {{ formatRoundTime(round.projectedEndsAt) }}
                            <span
                                v-if="round.actualEndsAt"
                                class="block text-xs text-text-muted"
                                >{{ $t('Actual') }}:
                                {{ formatRoundTime(round.actualStartsAt) }} –
                                {{ formatRoundTime(round.actualEndsAt) }}</span
                            >
                        </td>
                        <td class="flex flex-wrap gap-1 py-1">
                            <Button
                                v-if="props.canManage"
                                type="button"
                                size="sm"
                                variant="ghost"
                                @click="reset(round.key)"
                                >{{ $t('Reset') }}</Button
                            >
                            <template
                                v-if="props.canManage && round.openMatches > 0"
                            >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    @click="apply(round, 'planned')"
                                    >{{ $t('Apply plan to round') }}</Button
                                >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    @click="apply(round, 'projected')"
                                    >{{
                                        $t('Apply projection to round')
                                    }}</Button
                                >
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="flex flex-col gap-1">
            <Label for="plan-notes">{{ $t('Notes') }}</Label>
            <textarea
                id="plan-notes"
                v-model="form.notes"
                rows="2"
                class="rounded-controls edge-controls border-border bg-surface p-2 text-sm"
                :disabled="!props.canManage"
            />
        </div>

        <div v-if="props.canManage" class="flex items-center justify-end gap-3">
            <span
                v-if="form.isDirty"
                class="text-sm text-warning"
                role="status"
                >{{ $t('Unsaved changes') }}</span
            >
            <Button type="submit" :disabled="form.processing">{{
                $t('Save plan')
            }}</Button>
        </div>
    </form>
</template>
