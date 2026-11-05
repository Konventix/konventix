<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    formatDateTime,
    toInstant,
    toLocalDateTimeInput,
} from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import {
    desk as competitionDesk,
    index as competitionsIndex,
    transition as transitionCompetition,
    update as updateCompetition,
} from '@/routes/admin/competitions';
import CompetitionDeadlineField from '../../../components/admin/CompetitionDeadlineField.vue';
import GrandPrixSettingsFields from '../../../components/admin/GrandPrixSettingsFields.vue';
import PrizesPanel from '../../../components/admin/PrizesPanel.vue';
import SignupCloseSuggestion from '../../../components/admin/SignupCloseSuggestion.vue';
import StagesPanel from '../../../components/admin/StagesPanel.vue';
import {
    checkInModeLabel,
    consoleStatusLabel,
    formatLabel,
    gameServerResultsLabel,
    proofPolicyLabel,
    resultSubmissionModeLabel,
} from '../../../components/public/labels';

/**
 * One competition and its first stage (design §7.1, §9), plus the lifecycle
 * an organizer drives it through (§4).
 *
 * The lifecycle is buttons, not a field: each one posts the state it moves
 * to, and `CompetitionStatus`'s transition table decides whether that move
 * exists at all — a stale page offering "start" gets a field error back
 * rather than a silent write. Starting additionally needs a drawn bracket
 * and no incomplete roster; the server says which one it was.
 *
 * The format of a drawn bracket is frozen: the matches that exist have its
 * shape, and a redraw is a deliberate act of its own.
 */
type Props = {
    prizes: Konventix.Competition.Data.PrizesPanelData;
    competition: Konventix.Competition.Data.CompetitionData & {
        id: string;
        brandName: string;
        status: string;
        publishedAt: string | null;
        stageGenerated: boolean;
        entrants: number;
    };
    events: { id: string; name: string; brandId: string }[];
    /** Event ULID => its start as an instant, for the signup-close suggestion (D-CMP-42). */
    eventStarts: Record<string, string>;
    disciplines: {
        id: string;
        name: string;
        brandId: string;
        teamSize: number;
        hasGame: boolean;
        gameServerResults: string;
    }[];
    options: {
        stageFormat: string[];
        checkInMode: string[];
        resultSubmissionMode: string[];
        proofPolicy: string[];
        gameServerResults: string[];
    };
    transitions: { status: string; label: string }[];
    stages: Konventix.Competition.Data.StageRowData[];
    stageOptions: { format: string[]; entrySource: string[] };
    canManage: boolean;
    slots: {
        module: string;
        component: string;
        props: Record<string, unknown>;
    }[];
};

const props = defineProps<Props>();

const form = useForm({
    eventId: props.competition.eventId,
    disciplineId: props.competition.disciplineId,
    name: props.competition.name,
    slug: props.competition.slug,
    description: props.competition.description ?? '',
    rules: props.competition.rules ?? '',
    maxEntrants: props.competition.maxEntrants,
    signupOpensAt: toLocalDateTimeInput(props.competition.signupOpensAt),
    signupClosesAt: toLocalDateTimeInput(props.competition.signupClosesAt),
    startsAt: toLocalDateTimeInput(props.competition.startsAt),
    mustFinishBy: toLocalDateTimeInput(props.competition.mustFinishBy),
    stageName: props.competition.stageName,
    stageFormat: props.competition.stageFormat,
    stageSettings: props.competition.stageSettings,
    checkInMode: props.competition.checkInMode,
    checkInOpensMinutesBefore: props.competition.checkInOpensMinutesBefore,
    requiresEventCheckIn: props.competition.requiresEventCheckIn,
    resultSubmissionMode: props.competition.resultSubmissionMode,
    proofPolicy: props.competition.proofPolicy,
    gameServerResults: (props.competition.gameServerResults ?? null) as
        string | null,
    gameServerConfirmMinutes: props.competition.gameServerConfirmMinutes,
});

const selectedDiscipline = computed(
    () =>
        props.disciplines.find((each) => each.id === form.disciplineId) ?? null,
);

const gameServerModeInEffect = computed(
    () =>
        form.gameServerResults ??
        selectedDiscipline.value?.gameServerResults ??
        'automatic',
);

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.transform((data) => ({
        ...data,
        description: data.description === '' ? null : data.description,
        rules: data.rules === '' ? null : data.rules,
        signupOpensAt: toInstant(data.signupOpensAt),
        signupClosesAt: toInstant(data.signupClosesAt),
        startsAt: toInstant(data.startsAt),
        mustFinishBy: toInstant(data.mustFinishBy),
    })).put(updateCompetition(props.competition.id).url, {
        preserveScroll: true,
    });
}

/**
 * The lifecycle posts on its own rather than through `form`, so its refusal
 * ("you cannot start from here", "no bracket drawn yet") arrives outside the
 * form's error bag and is held here for the message below the buttons.
 */
const transitionError = ref<string | undefined>(undefined);

/**
 * The two moves nothing comes back from — `Cancelled` and `Finished` are
 * terminal (`CompetitionStatus::isTerminal()`) — ask first, and cancelling is
 * styled as the destructive act it is (final review, part 3, I2).
 */
const ask = useConfirm();

function terminalQuestions(): Record<
    string,
    { title: string; description: string }
> {
    return {
        cancelled: {
            title: trans('Cancel this competition?'),
            description: trans(
                'It will not be played. The public page stays up, marked as cancelled, and nothing moves from here: it cannot be reopened.',
            ),
        },
        finished: {
            title: trans('Finish this competition?'),
            description: trans(
                'The standings become final and nothing moves from here. Open matches stay unplayed.',
            ),
        },
    };
}

async function choose(option: {
    status: string;
    label: string;
}): Promise<void> {
    const question = terminalQuestions()[option.status];

    if (question === undefined) {
        move(option.status);

        return;
    }

    if (
        !(await ask({
            title: question.title,
            body: question.description,
            confirmLabel: option.label,
            cancelLabel: trans('Keep it'),
            destructive: option.status === 'cancelled',
        }))
    ) {
        return;
    }

    move(option.status);
}

function move(status: string): void {
    transitionError.value = undefined;

    router.post(
        transitionCompetition(props.competition.id).url,
        { status },
        {
            preserveScroll: true,
            onError: (errors) => {
                transitionError.value = errors.status;
            },
        },
    );
}
</script>

<template>
    <Head
        :title="$t(':name — Competition', { name: props.competition.name })"
    />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.competition.name"
            :description="props.competition.brandName"
        >
            <span
                class="inline-flex rounded-full bg-subtle px-2 py-0.5 text-xs font-medium text-text-muted"
            >
                {{ consoleStatusLabel(props.competition.status) }}
            </span>
            <!-- Other modules' links out of this page (competition sponsors
                 and prizes design §4): Sponsoring's Competition › Sponsors. -->
            <template
                v-for="slot in props.slots"
                :key="`${slot.module}-${slot.component}`"
            >
                <component
                    :is="resolveRegisteredComponent(slot.component)"
                    v-if="resolveRegisteredComponent(slot.component)"
                    v-bind="slot.props"
                />
            </template>
            <Button variant="outline" as-child>
                <Link :href="competitionsIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All competitions') }}
                </Link>
            </Button>
            <Button as-child>
                <Link :href="competitionDesk(props.competition.id).url">
                    {{ $t('Tournament desk') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <Card>
            <CardHeader>
                <CardTitle>{{ $t('Lifecycle') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-3">
                <p class="text-sm text-text-muted">
                    {{
                        $tChoice(
                            '{1} :count entrant, incomplete rosters included.|[0,*] :count entrants, incomplete rosters included.',
                            props.competition.entrants,
                        )
                    }}
                    <template v-if="props.competition.publishedAt">
                        {{
                            $t('Published :time.', {
                                time: formatDateTime(
                                    props.competition.publishedAt,
                                ),
                            })
                        }}
                    </template>
                    <template v-if="!props.competition.stageGenerated">
                        {{
                            $t(
                                'The bracket has not been drawn yet, so it cannot start.',
                            )
                        }}
                    </template>
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-for="option in props.transitions"
                        :key="option.status"
                        type="button"
                        :variant="
                            option.status === 'cancelled'
                                ? 'destructive'
                                : 'outline'
                        "
                        size="sm"
                        @click="choose(option)"
                    >
                        {{ option.label }}
                    </Button>
                    <span
                        v-if="props.transitions.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'This competition is history — nothing moves from here.',
                            )
                        }}
                    </span>
                </div>
                <InputError :message="transitionError" role="alert" />
            </CardContent>
        </Card>

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Identity') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="competition-name">{{
                                $t('Name')
                            }}</Label>
                            <Input id="competition-name" v-model="form.name" />
                            <InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="competition-slug">{{
                                $t('Slug')
                            }}</Label>
                            <Input id="competition-slug" v-model="form.slug" />
                            <InputError :message="form.errors.slug" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="competition-event">{{
                                $t('Event')
                            }}</Label>
                            <NativeSelect
                                id="competition-event"
                                v-model="form.eventId"
                            >
                                <option
                                    v-for="event in props.events"
                                    :key="event.id"
                                    :value="event.id"
                                >
                                    {{ event.name }}
                                </option>
                            </NativeSelect>
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'Frozen once teams have entered — teams belong to one event.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.eventId" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="competition-discipline">
                                {{ $t('Discipline') }}
                            </Label>
                            <NativeSelect
                                id="competition-discipline"
                                v-model="form.disciplineId"
                            >
                                <option
                                    v-for="discipline in props.disciplines"
                                    :key="discipline.id"
                                    :value="discipline.id"
                                >
                                    {{
                                        $t(':name (:size per team)', {
                                            name: discipline.name,
                                            size: String(discipline.teamSize),
                                        })
                                    }}
                                </option>
                            </NativeSelect>
                            <InputError :message="form.errors.disciplineId" />
                        </div>
                        <div class="grid gap-2 sm:col-span-2">
                            <Label for="competition-description">
                                {{ $t('Description') }}
                            </Label>
                            <textarea
                                id="competition-description"
                                v-model="form.description"
                                rows="4"
                                class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                            />
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'Markdown. Shown on the public competition page.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.description" />
                        </div>
                        <div class="grid gap-2 sm:col-span-2">
                            <Label for="competition-rules">{{
                                $t('Rules')
                            }}</Label>
                            <textarea
                                id="competition-rules"
                                v-model="form.rules"
                                rows="6"
                                class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                            />
                            <InputError :message="form.errors.rules" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('When') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <DateTimeField
                            id="competition-signup-opens"
                            v-model="form.signupOpensAt"
                            :label="$t('Signup opens')"
                            :hint="$t('Empty means no lower bound.')"
                            :error="form.errors.signupOpensAt"
                        />
                        <DateTimeField
                            id="competition-signup-closes"
                            v-model="form.signupClosesAt"
                            :label="$t('Signup closes')"
                            :hint="
                                $t(
                                    'Empty means no upper bound; closing signup by hand works regardless.',
                                )
                            "
                            :error="form.errors.signupClosesAt"
                        />
                        <SignupCloseSuggestion
                            :event-start="eventStarts[form.eventId] ?? null"
                            :current="form.signupClosesAt"
                            @use="
                                (value: string) => (form.signupClosesAt = value)
                            "
                        />
                        <DateTimeField
                            id="competition-starts"
                            v-model="form.startsAt"
                            :label="$t('Starts')"
                            :hint="
                                $t(
                                    'What the published programme shows as this contest\'s start.',
                                )
                            "
                            :error="form.errors.startsAt"
                        />
                        <CompetitionDeadlineField
                            v-model="form.mustFinishBy"
                            :error="form.errors.mustFinishBy"
                        />
                    </CardContent>
                </Card>
            </div>

            <div class="flex flex-col gap-6">
                <Card id="first-stage" class="scroll-mt-4">
                    <CardHeader>
                        <CardTitle>{{ $t('First stage') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div class="grid gap-2">
                            <Label for="stage-name">{{
                                $t('Stage name')
                            }}</Label>
                            <Input id="stage-name" v-model="form.stageName" />
                            <InputError :message="form.errors.stageName" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="stage-format">{{ $t('Format') }}</Label>
                            <NativeSelect
                                id="stage-format"
                                v-model="form.stageFormat"
                                :disabled="props.competition.stageGenerated"
                            >
                                <option
                                    v-for="value in props.options.stageFormat"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ formatLabel(value) }}
                                </option>
                            </NativeSelect>
                            <p
                                v-if="props.competition.stageGenerated"
                                class="text-xs text-text-muted"
                            >
                                {{
                                    $t(
                                        'The bracket is drawn; its format is frozen.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.stageFormat" />
                        </div>
                        <GrandPrixSettingsFields
                            v-if="form.stageFormat === 'grand_prix'"
                            v-model="form.stageSettings"
                            :errors="form.errors"
                            error-prefix="stageSettings"
                        />
                        <div class="grid gap-2">
                            <Label for="competition-max">
                                {{ $t('Participant limit') }}
                            </Label>
                            <Input
                                id="competition-max"
                                v-model.number="form.maxEntrants"
                                type="number"
                                min="2"
                                :placeholder="$t('No limit')"
                            />
                            <InputError :message="form.errors.maxEntrants" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Check-in') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div class="grid gap-2">
                            <Label for="check-in-mode">{{ $t('Mode') }}</Label>
                            <NativeSelect
                                id="check-in-mode"
                                v-model="form.checkInMode"
                            >
                                <option
                                    v-for="value in props.options.checkInMode"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ checkInModeLabel(value) }}
                                </option>
                            </NativeSelect>
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'No check-in means every registered entrant counts as ready. The desk can always check a team in.',
                                    )
                                }}
                            </p>
                            <InputError :message="form.errors.checkInMode" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="check-in-minutes">
                                {{
                                    $t(
                                        'Self-service opens (minutes before start)',
                                    )
                                }}
                            </Label>
                            <Input
                                id="check-in-minutes"
                                v-model.number="form.checkInOpensMinutesBefore"
                                type="number"
                                min="0"
                            />
                            <InputError
                                :message="form.errors.checkInOpensMinutesBefore"
                            />
                        </div>
                        <label class="flex items-center gap-2 text-sm">
                            <input
                                v-model="form.requiresEventCheckIn"
                                type="checkbox"
                                class="size-4 rounded border-border"
                            />
                            {{
                                $t(
                                    'Every roster member must be through the event door',
                                )
                            }}
                        </label>
                        <InputError
                            :message="form.errors.requiresEventCheckIn"
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{{ $t('Results') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div class="grid gap-2">
                            <Label for="result-mode">{{
                                $t('Who reports')
                            }}</Label>
                            <NativeSelect
                                id="result-mode"
                                v-model="form.resultSubmissionMode"
                            >
                                <option
                                    v-for="value in props.options
                                        .resultSubmissionMode"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ resultSubmissionModeLabel(value) }}
                                </option>
                            </NativeSelect>
                            <p class="text-xs text-text-muted">
                                {{
                                    $t(
                                        'The desk can always record, whatever this says.',
                                    )
                                }}
                            </p>
                            <InputError
                                :message="form.errors.resultSubmissionMode"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="proof-policy">{{ $t('Proof') }}</Label>
                            <NativeSelect
                                id="proof-policy"
                                v-model="form.proofPolicy"
                            >
                                <option
                                    v-for="value in props.options.proofPolicy"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ proofPolicyLabel(value) }}
                                </option>
                            </NativeSelect>
                            <InputError :message="form.errors.proofPolicy" />
                        </div>
                        <template v-if="selectedDiscipline?.hasGame">
                            <div class="grid gap-2">
                                <Label for="game-server-results">{{
                                    $t('Results from the game server')
                                }}</Label>
                                <NativeSelect
                                    id="game-server-results"
                                    v-model="form.gameServerResults"
                                >
                                    <option :value="null">
                                        {{
                                            $t('As in the discipline (:mode)', {
                                                mode: gameServerResultsLabel(
                                                    selectedDiscipline.gameServerResults,
                                                ),
                                            })
                                        }}
                                    </option>
                                    <option
                                        v-for="value in props.options
                                            .gameServerResults"
                                        :key="value"
                                        :value="value"
                                    >
                                        {{ gameServerResultsLabel(value) }}
                                    </option>
                                </NativeSelect>
                                <InputError
                                    :message="form.errors.gameServerResults"
                                />
                            </div>
                            <div
                                v-if="
                                    gameServerModeInEffect === 'sides_confirm'
                                "
                                class="grid gap-2"
                            >
                                <Label for="game-server-confirm-minutes">{{
                                    $t('Minutes the teams have to confirm')
                                }}</Label>
                                <Input
                                    id="game-server-confirm-minutes"
                                    v-model.number="
                                        form.gameServerConfirmMinutes
                                    "
                                    type="number"
                                    min="1"
                                    max="120"
                                />
                                <p class="text-xs text-text-muted">
                                    {{
                                        $t(
                                            'After that the desk gets the result. Nothing is recorded on its own.',
                                        )
                                    }}
                                </p>
                                <InputError
                                    :message="
                                        form.errors.gameServerConfirmMinutes
                                    "
                                />
                            </div>
                        </template>
                    </CardContent>
                </Card>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </div>
        </form>

        <!--
            Its own form (add) and its own delete calls, so it lives outside
            `submit`'s form rather than nested inside it — nesting a `<form>`
            inside another is invalid HTML.
        -->
        <StagesPanel
            :competition-id="props.competition.id"
            :stages="props.stages"
            :formats="props.stageOptions.format"
            :can-manage="props.canManage"
        />

        <!-- Its own form and its own save (competition sponsors and prizes
             design §4), outside `submit`'s form like StagesPanel. -->
        <PrizesPanel
            :competition-id="props.competition.id"
            :panel="props.prizes"
            :can-manage="props.canManage"
        />
    </div>
</template>
