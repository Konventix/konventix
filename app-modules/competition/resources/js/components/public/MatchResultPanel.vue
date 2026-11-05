<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { confirm, dispute, report, start } from '@/routes/competition/matches';
import { confirm as confirmServerResult } from '@/routes/competition/matches/server-result';
import { sideName } from '../bracket/bracketModel';
import ProofUpload from './ProofUpload.vue';

/**
 * Report, confirm, dispute — for a member of a side (design §8.2, §8.4).
 *
 * What is offered is the server's reading (`MatchViewerData`), and each
 * Action decides again; a refusal comes back as the `result` error under
 * the form that caused it.
 *
 * - **Report**: one score per side, keyed by slot position like every claim
 *   in §8. A second report replaces the side's own first one.
 * - **Confirm** takes no scores: the confirming side says "what they wrote
 *   is right" and cannot mistype it. It stays on offer during a dispute,
 *   because agreeing after all settles the match and closes the dispute on
 *   the server (fix wave B, item 12); the panel says so beside the button.
 * - **Dispute** needs a reason, and lands where the desk already looks —
 *   its open-dispute panel (§8.4).
 * - **Game server result** (spec A8, `sides_confirm`): what the server
 *   reported waits for both teams' confirm. A team may dispute it instead,
 *   or report its own result, which replaces the server's. Where the desk
 *   confirms (`desk_confirm`, or past the confirm window) the panel says so
 *   and offers no confirm.
 *
 * **Proof**: where the competition takes proofs (`proofAccepted`) the report
 * form carries the upload control; where it requires one the Report button
 * waits for it, and the server decides again (#322).
 */
const props = defineProps<{
    competition: Konventix.Competition.Data.CompetitionDetailData;
    match: Konventix.Competition.Data.BracketMatchData;
    viewer: Konventix.Competition.Data.MatchViewerData;
}>();

const reportForm = useForm<{
    scores: Record<number, string>;
    proofMediaId: string | null;
}>({
    scores: Object.fromEntries(
        props.match.sides.map((side) => [
            side.position,
            String(props.viewer.ownReport?.[side.position] ?? ''),
        ]),
    ),
    proofMediaId: null,
});

const disputeForm = useForm({ reason: '' });

// A proof still travelling must not be left behind by a Report pressed meanwhile.
const proofUploading = ref(false);

useUnsavedChanges(() => reportForm.isDirty || disputeForm.isDirty);

const confirmError = ref<string | undefined>();
const startError = ref<string | undefined>();
const serverConfirmError = ref<string | undefined>();

function url(route: typeof report | typeof confirmServerResult): string {
    return route({
        competition: props.competition.id,
        match: props.match.id,
    }).url;
}

function submitReport(): void {
    reportForm
        .transform((data) => ({
            scores: Object.fromEntries(
                Object.entries(data.scores).map(([position, score]) => [
                    position,
                    score === '' ? null : Number(score),
                ]),
            ),
            proofMediaId: data.proofMediaId,
        }))
        .post(url(report), {
            preserveScroll: true,
            onSuccess: () => reportForm.reset('proofMediaId'),
        });
}

function submitStart(): void {
    startError.value = undefined;

    router.post(
        url(start),
        {},
        {
            preserveScroll: true,
            onError: (errors) => (startError.value = errors.result),
        },
    );
}

function submitConfirm(): void {
    confirmError.value = undefined;

    router.post(
        url(confirm),
        {},
        {
            preserveScroll: true,
            onError: (errors) => (confirmError.value = errors.result),
        },
    );
}

function submitServerConfirm(): void {
    serverConfirmError.value = undefined;

    router.post(
        url(confirmServerResult),
        {},
        {
            preserveScroll: true,
            onError: (errors) => (serverConfirmError.value = errors.result),
        },
    );
}

function submitDispute(): void {
    disputeForm.post(url(dispute), {
        preserveScroll: true,
        onSuccess: () => disputeForm.reset(),
    });
}

const race = computed(() => props.competition.grandPrix);

function claim(scores: Record<number, number | null>): string {
    if (race.value) {
        // A race's claim reads as its finishing order, not as "A 3 : B 1".
        const placement = race.value.resultUnit === 'placement';

        return props.match.sides
            .filter((side) => side.entrantId !== null)
            .sort((a, b) => {
                const x = scores[a.position] ?? (placement ? 1e9 : -1);
                const y = scores[b.position] ?? (placement ? 1e9 : -1);

                return placement ? x - y : y - x;
            })
            .map(
                (side) =>
                    `${scores[side.position] ?? '–'}${placement ? '.' : ''} ${sideName(side)}`,
            )
            .join(', ');
    }

    return props.match.sides
        .map((side) => `${sideName(side)} ${scores[side.position] ?? '–'}`)
        .join(' : ');
}
</script>

<template>
    <section
        class="flex flex-col gap-4 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        aria-labelledby="result-heading"
    >
        <h2 id="result-heading" class="text-lg font-medium text-text">
            {{ $t('Your result') }}
        </h2>

        <p
            v-if="props.competition.resultSubmissionMode === 'desk_only'"
            class="text-sm text-text-muted"
        >
            {{
                $t(
                    'In this tournament, the organizers enter the results. Come to the tournament desk after the match.',
                )
            }}
        </p>

        <p
            v-if="props.match.disputed"
            role="status"
            class="text-sm text-danger"
        >
            {{
                $t(
                    'This result is disputed. The organizers decide and explain their decision in the history.',
                )
            }}
        </p>

        <p v-if="props.viewer.opposingReport" class="text-sm text-text">
            {{ $t('Your opponent reports:') }}
            <strong>{{ claim(props.viewer.opposingReport) }}</strong>
        </p>

        <p
            v-if="props.viewer.ownReport && !props.viewer.opposingReport"
            class="text-sm text-text-muted"
        >
            {{
                $t(
                    'You reported :score. The result counts once your opponent confirms it.',
                    { score: claim(props.viewer.ownReport) },
                )
            }}
        </p>

        <div v-if="props.viewer.canStart" class="flex flex-col gap-1">
            <p class="text-sm text-text">
                {{
                    $t(
                        'Both teams are here? Start the match so the organizers see it is being played.',
                    )
                }}
            </p>
            <div>
                <Button @click="submitStart">{{ $t('Start match') }}</Button>
            </div>
            <InputError :message="startError" role="alert" />
        </div>

        <div
            v-if="props.viewer.serverReport"
            class="flex flex-col gap-1"
            role="status"
        >
            <p
                v-if="props.viewer.serverReportWithDesk"
                class="text-sm text-text"
            >
                {{
                    $t(
                        'The game server reported :score. The organizers decide on it; you can still dispute it or report your own result.',
                        { score: claim(props.viewer.serverReport) },
                    )
                }}
            </p>
            <p v-else class="text-sm text-text">
                {{
                    $t(
                        'The game server reported :score. Confirm it or dispute it.',
                        { score: claim(props.viewer.serverReport) },
                    )
                }}
            </p>
            <p
                v-if="props.viewer.serverReportWinnerName"
                class="text-sm text-text"
            >
                {{
                    $t('Server names :team as winner', {
                        team: props.viewer.serverReportWinnerName,
                    })
                }}
            </p>
            <p
                v-if="
                    props.viewer.serverReportConfirmedByYou &&
                    !props.viewer.serverReportWithDesk
                "
                class="text-sm text-text-muted"
            >
                {{ $t('Your team confirmed. Waiting for the other team.') }}
            </p>
            <div v-if="props.viewer.canConfirmServer">
                <Button @click="submitServerConfirm">{{
                    $t('Confirm the game server result')
                }}</Button>
            </div>
            <InputError :message="serverConfirmError" role="alert" />
        </div>

        <div v-if="props.viewer.canConfirm" class="flex flex-col gap-1">
            <p v-if="props.match.disputed" class="text-sm text-text">
                {{
                    $t(
                        'Do you agree with your opponent’s result after all? If you confirm it, it counts and the dispute is settled.',
                    )
                }}
            </p>
            <div>
                <Button @click="submitConfirm">{{
                    $t('Confirm result')
                }}</Button>
            </div>
            <InputError :message="confirmError" role="alert" />
        </div>

        <form
            v-if="props.viewer.canReport"
            class="flex flex-col gap-3"
            @submit.prevent="submitReport"
        >
            <h3 class="text-sm font-medium text-text">
                {{
                    props.viewer.opposingReport
                        ? $t('Report a different result')
                        : $t('Report result')
                }}
            </h3>
            <div class="flex flex-wrap gap-3">
                <div
                    v-for="side in props.match.sides"
                    :key="side.position"
                    class="flex flex-col gap-1"
                >
                    <Label :for="`score-${side.position}`">{{
                        sideName(side)
                    }}</Label>
                    <Input
                        :id="`score-${side.position}`"
                        v-model="reportForm.scores[side.position]"
                        type="number"
                        :min="race?.resultUnit === 'placement' ? 1 : 0"
                        :max="
                            race?.resultUnit === 'placement'
                                ? props.match.sides.length
                                : undefined
                        "
                        class="w-24"
                        :aria-invalid="
                            reportForm.errors.scores ? 'true' : undefined
                        "
                        :aria-describedby="
                            reportForm.errors.scores
                                ? 'report-error'
                                : undefined
                        "
                    />
                </div>
            </div>
            <p v-if="race" class="text-sm text-text-muted">
                {{
                    race.resultUnit === 'placement'
                        ? $t(
                              'Enter every driver’s finishing place: 1 for the winner, no place twice. Leave the place empty for a driver who did not finish.',
                          )
                        : $t(
                              'Enter the points every driver has on the result screen.',
                          )
                }}
            </p>
            <InputError id="report-error" :message="reportForm.errors.scores" />
            <ProofUpload
                v-if="props.competition.proofAccepted && props.viewer.entrantId"
                v-model="reportForm.proofMediaId"
                v-model:uploading="proofUploading"
                :refused="reportForm.errors.proofMediaId"
                :competition-id="props.competition.id"
                :entrant-id="props.viewer.entrantId"
                :required="props.competition.proofRequired"
            />
            <p
                v-if="props.competition.proofRequired"
                class="text-sm text-text-muted"
            >
                {{
                    $t('This tournament needs a proof image with every result.')
                }}
            </p>
            <InputError :message="reportForm.errors.proofMediaId" />
            <div class="flex flex-wrap items-center gap-3">
                <Button
                    type="submit"
                    :disabled="
                        reportForm.processing ||
                        proofUploading ||
                        (props.competition.proofRequired &&
                            reportForm.proofMediaId === null)
                    "
                >
                    {{ $t('Report') }}
                </Button>
                <span
                    v-if="reportForm.isDirty"
                    role="status"
                    class="text-sm text-warning"
                    >{{ $t('Unsaved changes') }}</span
                >
            </div>
        </form>

        <form
            v-if="props.viewer.canDispute"
            class="flex flex-col gap-2"
            @submit.prevent="submitDispute"
        >
            <Label for="dispute-reason">{{ $t('Dispute result') }}</Label>
            <Textarea
                id="dispute-reason"
                v-model="disputeForm.reason"
                maxlength="500"
                rows="3"
                :aria-invalid="disputeForm.errors.reason ? 'true' : undefined"
                aria-describedby="dispute-hint dispute-error"
            />
            <p id="dispute-hint" class="text-sm text-text-muted">
                {{
                    $t(
                        'Say what is wrong. The organizers see both reports and decide.',
                    )
                }}
            </p>
            <InputError
                id="dispute-error"
                :message="disputeForm.errors.reason"
            />
            <div>
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="
                        disputeForm.processing || disputeForm.reason === ''
                    "
                >
                    {{ $t('Dispute result') }}
                </Button>
            </div>
        </form>
    </section>
</template>
