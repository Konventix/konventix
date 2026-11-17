<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed, nextTick } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as disciplinesIndex,
    update as updateDiscipline,
} from '@/routes/admin/disciplines';
import DisciplineDefaultsCard from '../../../components/admin/DisciplineDefaultsCard.vue';
import type { DisciplineFormFields } from '../../../components/admin/disciplineForm';
import DisciplineIdentityCard from '../../../components/admin/DisciplineIdentityCard.vue';

/**
 * One discipline (ADR-0024, ADR-0062): its identity and the contest
 * defaults it hands every competition — team size, the duration hint the
 * later schedule estimator reads, and whether a draw is a possible result.
 *
 * Team size freezes once a competition runs this discipline: it is the
 * ceiling a roster is checked against and the number that decides whether an
 * entrant is incomplete, so changing it mid-event would re-classify teams
 * that were complete when they entered. `UpdateDiscipline` is the authority
 * and refuses it server-side; the form only disables what it can see.
 *
 * The linked-account requirement (design §5.6) does not freeze: switching it
 * changes no entrant or roster that already exists, and it applies at the
 * next entry or join.
 *
 * The game is picked from Competition's copy of GameOps' catalogue
 * (ADR-0062), together with one of its modes and the map pool the veto runs
 * over (GameOps design §9.1). Null for every kind that is not a video game.
 */
const props = defineProps<{
    discipline: Konventix.Competition.Data.DisciplineData & {
        id: string;
        brandName: string;
    };
    options: {
        kind: string[];
        linkedProvider: { value: string; label: string }[];
        gameServerResults: string[];
    };
    competitions: number;
    catalogue: Konventix.Competition.Data.GameCatalogueOptionData[];
}>();

function seed(): DisciplineFormFields {
    return {
        kind: props.discipline.kind,
        name: props.discipline.name,
        slug: props.discipline.slug,
        teamSize: props.discipline.teamSize,
        avgMatchMinutes: props.discipline.avgMatchMinutes,
        allowDraws: props.discipline.allowDraws,
        gameId: props.discipline.gameId ?? '',
        gameMode: (props.discipline.gameMode ?? null) as string | null,
        mapPool: [...(props.discipline.mapPool ?? [])] as string[],
        requiresLinkedProvider: (props.discipline.requiresLinkedProvider ??
            null) as string | null,
        gameServerResults: props.discipline.gameServerResults as string,
    };
}

const form = useForm(seed());

// The account the selected mode places players by (D-GOP-31, A2 #780).
const engineAccount = computed<string | null>(
    () =>
        props.catalogue
            .find((game) => game.id === form.gameId)
            ?.modes.find((mode) => mode.key === form.gameMode)?.capabilities
            .requiredAccount ?? null,
);

// A save redirects back to this page, which keeps the component (and its
// form) alive: the server may have trimmed or de-duplicated the map pool or
// dropped a mode, so take the saved values from the fresh props. Only on
// success: a validation error keeps the person's edits.
function reseed(): void {
    void nextTick(() => {
        form.defaults(seed());
        form.reset();
    });
}

useUnsavedChanges(() => form.isDirty);

const frozen = props.competitions > 0;

function submit(): void {
    form.transform((data) => ({
        ...data,
        gameId: data.gameId === '' ? null : data.gameId,
        mapPool: data.mapPool.length === 0 ? null : data.mapPool,
    })).put(updateDiscipline(props.discipline.id).url, {
        preserveScroll: true,
        onSuccess: reseed,
    });
}
</script>

<template>
    <Head :title="$t(':name — Discipline', { name: props.discipline.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="props.discipline.name"
            :description="props.discipline.brandName"
        >
            <span
                v-if="frozen"
                class="inline-flex rounded-full bg-warning/15 px-2 py-0.5 text-xs font-medium text-warning"
            >
                {{
                    $tChoice(
                        '{1} :count competition — team size frozen|[0,*] :count competitions — team size frozen',
                        props.competitions,
                    )
                }}
            </span>
            <Button variant="outline" as-child>
                <Link :href="disciplinesIndex().url">
                    <ArrowLeft class="size-4" />
                    {{ $t('All disciplines') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <form
            class="grid grid-cols-1 gap-6 lg:grid-cols-3"
            @submit.prevent="submit"
        >
            <div class="flex flex-col gap-6 lg:col-span-2">
                <DisciplineIdentityCard
                    :discipline-form="form"
                    :frozen="frozen"
                    :kinds="props.options.kind"
                    :game-server-results="props.options.gameServerResults"
                    :catalogue="props.catalogue"
                />
            </div>

            <div class="flex flex-col gap-6">
                <DisciplineDefaultsCard
                    :discipline-form="form"
                    :frozen="frozen"
                    :linked-providers="props.options.linkedProvider"
                    :engine-account="engineAccount"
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
    </div>
</template>
