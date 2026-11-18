<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import {
    desk as competitionDesk,
    index as competitionsIndex,
    update as updateCompetition,
} from '@/routes/admin/competitions';
import CompetitionEditCheckInCard from '../../../components/admin/CompetitionEditCheckInCard.vue';
import CompetitionEditIdentityCard from '../../../components/admin/CompetitionEditIdentityCard.vue';
import CompetitionEditResultsCard from '../../../components/admin/CompetitionEditResultsCard.vue';
import CompetitionEditStageCard from '../../../components/admin/CompetitionEditStageCard.vue';
import CompetitionEditWhenCard from '../../../components/admin/CompetitionEditWhenCard.vue';
import type { CompetitionEditFields } from '../../../components/admin/competitionForms';
import CompetitionLifecycleCard from '../../../components/admin/CompetitionLifecycleCard.vue';
import PrizesPanel from '../../../components/admin/PrizesPanel.vue';
import StagesPanel from '../../../components/admin/StagesPanel.vue';
import { consoleStatusLabel } from '../../../components/public/labels';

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
const props = defineProps<{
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
    disciplines: Konventix.Competition.Data.DisciplineOptionData[];
    options: {
        stageFormat: string[];
        checkInMode: string[];
        resultSubmissionMode: string[];
        proofPolicy: string[];
        priority: string[];
        gameServerResults: string[];
    };
    transitions: { status: string; label: string }[];
    stages: Konventix.Competition.Data.StageRowData[];
    stageOptions: { format: string[]; entrySource: string[] };
    canManage: boolean;
    slots: Konventix.Competition.Data.CompetitionSlotData[];
}>();

const form = useForm<CompetitionEditFields>({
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
    priority: props.competition.priority,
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

        <CompetitionLifecycleCard
            :competition-id="props.competition.id"
            :entrants="props.competition.entrants"
            :published-at="props.competition.publishedAt"
            :stage-generated="props.competition.stageGenerated"
            :transitions="props.transitions"
        />

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <CompetitionEditIdentityCard
                    :competition-form="form"
                    :events="props.events"
                    :disciplines="props.disciplines"
                />

                <CompetitionEditWhenCard
                    :competition-form="form"
                    :event-starts="props.eventStarts"
                    :priorities="props.options.priority"
                />
            </div>

            <div class="flex flex-col gap-6">
                <CompetitionEditStageCard
                    :competition-form="form"
                    :stage-generated="props.competition.stageGenerated"
                    :entrants="props.competition.entrants"
                    :stage-formats="props.options.stageFormat"
                />

                <CompetitionEditCheckInCard
                    :competition-form="form"
                    :check-in-modes="props.options.checkInMode"
                />

                <CompetitionEditResultsCard
                    :competition-form="form"
                    :disciplines="props.disciplines"
                    :result-submission-modes="
                        props.options.resultSubmissionMode
                    "
                    :proof-policies="props.options.proofPolicy"
                    :game-server-results="props.options.gameServerResults"
                />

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
