<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { disciplineKindLabel, gameServerResultsLabel } from '../public/labels';
import type { DisciplineFormFields } from './disciplineForm';
import DisciplineGameFields from './DisciplineGameFields.vue';

/**
 * The "Identity" card of the discipline form: name, slug, kind, and the game
 * picked from Competition's copy of GameOps' catalogue with its mode, map pool
 * and default result source (ADR-0062). A suggested team size is applied only
 * while team size is not frozen.
 */
const props = defineProps<{
    disciplineForm: InertiaForm<DisciplineFormFields>;
    frozen: boolean;
    kinds: string[];
    gameServerResults: string[];
    catalogue: Konventix.Competition.Data.GameCatalogueOptionData[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.disciplineForm;
// Whether a server reports results is the mode's published capability
// (A2, #780), never the engine string. Before a mode is picked, any mode of
// the game that reports counts; an unknown game reports nothing.
const reportsFromServer = computed(() => {
    const game = props.catalogue.find((entry) => entry.id === form.gameId);
    const mode = game?.modes.find((entry) => entry.key === form.gameMode);

    if (mode) {
        return mode.capabilities.reportsResults;
    }

    return (
        game?.modes.some((entry) => entry.capabilities.reportsResults) ?? false
    );
});

// D-GOP-31: the engine owns "needs Steam". Picking a mode prefills the
// discipline's signup rule from it while none is set; an organizer's own
// rule is never overwritten, and a weaker one is warned about, not refused.
watch(
    () => form.gameMode,
    (key) => {
        const account =
            props.catalogue
                .find((game) => game.id === form.gameId)
                ?.modes.find((mode) => mode.key === key)?.capabilities
                .requiredAccount ?? null;

        if (account !== null && form.requiresLinkedProvider === null) {
            form.requiresLinkedProvider = account;
        }
    },
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Identity') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="discipline-name">{{ $t('Name') }}</Label>
                <Input id="discipline-name" v-model="form.name" />
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="discipline-slug">{{ $t('Slug') }}</Label>
                <Input id="discipline-slug" v-model="form.slug" />
                <InputError :message="form.errors.slug" />
            </div>
            <div class="grid gap-2">
                <Label for="discipline-kind">{{ $t('Kind') }}</Label>
                <NativeSelect id="discipline-kind" v-model="form.kind">
                    <option
                        v-for="value in props.kinds"
                        :key="value"
                        :value="value"
                    >
                        {{ disciplineKindLabel(value) }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.kind" />
            </div>
            <div class="sm:col-span-2">
                <DisciplineGameFields
                    v-model:game-id="form.gameId"
                    v-model:game-mode="form.gameMode"
                    v-model:map-pool="form.mapPool"
                    :catalogue="props.catalogue"
                    :errors="form.errors as Record<string, string>"
                    @suggest-team-size="
                        (size) => {
                            if (!props.frozen) form.teamSize = size;
                        }
                    "
                />

                <div
                    v-if="form.gameId && reportsFromServer"
                    class="mt-4 grid gap-2"
                >
                    <Label for="discipline-game-server-results">{{
                        $t('Results from the game server')
                    }}</Label>
                    <NativeSelect
                        id="discipline-game-server-results"
                        v-model="form.gameServerResults"
                    >
                        <option
                            v-for="value in props.gameServerResults"
                            :key="value"
                            :value="value"
                        >
                            {{ gameServerResultsLabel(value) }}
                        </option>
                    </NativeSelect>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'The default for every competition of this discipline.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.gameServerResults" />
                </div>
            </div>
        </CardContent>
    </Card>
</template>
