<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';
import {
    index as competitionsIndex,
    store as storeCompetition,
} from '@/routes/admin/competitions';
import CompetitionCreateIdentityCard from '../../../components/admin/CompetitionCreateIdentityCard.vue';
import CompetitionCreateStageCard from '../../../components/admin/CompetitionCreateStageCard.vue';
import CompetitionCreateWhenCard from '../../../components/admin/CompetitionCreateWhenCard.vue';
import type { CompetitionCreateFields } from '../../../components/admin/competitionForms';
import { prefillSignupClose } from '../../../components/admin/signupCloseSuggestion';

/**
 * A new competition (design §9) — and its first stage in the same form,
 * because the format lives on the stage (§7.1) and a competition without one
 * has nowhere to keep it.
 *
 * It asks for identity, the field and the shape of the contest. The check-in
 * and result knobs start at their safe defaults — no check-in, desk-only
 * results, no proofs — and are edited on the competition's own screen once
 * it exists. Everything here is a draft: publishing is a lifecycle
 * transition with its own button and its own event (§4), never a checkbox on
 * a create form.
 *
 * The three moments are typed in the reader's own zone and sent as instants
 * (`toInstant`), because the columns store absolute moments (.ai/rules/js.md).
 */
const props = defineProps<{
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    /** Event ULID => its start as an instant, for the signup-close suggestion (D-CMP-42). */
    eventStarts: Record<string, string>;
    disciplines: {
        id: string;
        name: string;
        brandId: string;
        teamSize: number;
    }[];
    options: { stageFormat: string[] };
    selection: { brandId: string | null; eventId: string | null };
}>();

const form = useForm<CompetitionCreateFields>({
    brand_id: props.selection.brandId ?? props.brands[0]?.id ?? '',
    eventId: props.selection.eventId ?? '',
    disciplineId: '',
    name: '',
    slug: '',
    description: null as string | null,
    rules: null as string | null,
    maxEntrants: null as number | null,
    signupOpensAt: '',
    signupClosesAt: '',
    startsAt: '',
    stageName: 'Playoffs',
    stageFormat: props.options.stageFormat[0] ?? 'single_elimination',
    stageSettings:
        null as Konventix.Competition.Data.CompetitionData['stageSettings'],
    checkInMode: 'none',
    checkInOpensMinutesBefore: 60,
    requiresEventCheckIn: false,
    resultSubmissionMode: 'desk_only',
    proofPolicy: 'none',
});

useUnsavedChanges(() => form.isDirty);

const eventStart = computed(() => props.eventStarts[form.eventId] ?? null);

// Picking an event fills in the suggested close (D-CMP-42) as long as the
// organizer has not typed one themselves.
const closeEdited = ref(false);

watch(
    () => form.eventId,
    () => {
        const filled = prefillSignupClose(
            form.signupClosesAt,
            closeEdited.value,
            eventStart.value === null
                ? null
                : toLocalDateTimeInput(eventStart.value),
        );

        if (filled !== null) {
            form.signupClosesAt = filled;
        }
    },
    { immediate: true },
);

function setSignupClose(value: string): void {
    closeEdited.value = true;
    form.signupClosesAt = value;
}

function slugify(value: string): string {
    return value
        .toLowerCase()
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

watch(
    () => form.name,
    (name) => {
        form.slug = slugify(name);
    },
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        signupOpensAt: toInstant(data.signupOpensAt),
        signupClosesAt: toInstant(data.signupClosesAt),
        startsAt: toInstant(data.startsAt),
    })).post(storeCompetition().url);
}
</script>

<template>
    <Head :title="$t('New competition')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('New competition')"
            :description="$t('One contest, its discipline and its first stage')"
        >
            <Button variant="outline" as-child>
                <Link :href="competitionsIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All competitions') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <CompetitionCreateIdentityCard
                    :competition-form="form"
                    :brands="props.brands"
                    :events="props.events"
                    :disciplines="props.disciplines"
                />

                <CompetitionCreateWhenCard
                    :competition-form="form"
                    :event-start="eventStart"
                    @signup-close="setSignupClose"
                />
            </div>

            <div class="flex flex-col gap-6">
                <CompetitionCreateStageCard
                    :competition-form="form"
                    :stage-formats="props.options.stageFormat"
                />

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Create draft') }}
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
    </div>
</template>
