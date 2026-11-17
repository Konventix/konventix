<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    gameServerResultsLabel,
    proofPolicyLabel,
    resultSubmissionModeLabel,
} from '../public/labels';
import type { CompetitionEditFields } from './competitionForms';

/** The "Results" card of the competition edit form: who reports, proof, game-server results. */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionEditFields>;
    disciplines: Konventix.Competition.Data.DisciplineOptionData[];
    resultSubmissionModes: string[];
    proofPolicies: string[];
    gameServerResults: string[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;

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
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Results') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="result-mode">{{ $t('Who reports') }}</Label>
                <NativeSelect
                    id="result-mode"
                    v-model="form.resultSubmissionMode"
                >
                    <option
                        v-for="value in props.resultSubmissionModes"
                        :key="value"
                        :value="value"
                    >
                        {{ resultSubmissionModeLabel(value) }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{ $t('The desk can always record, whatever this says.') }}
                </p>
                <InputError :message="form.errors.resultSubmissionMode" />
            </div>
            <div class="grid gap-2">
                <Label for="proof-policy">{{ $t('Proof') }}</Label>
                <NativeSelect id="proof-policy" v-model="form.proofPolicy">
                    <option
                        v-for="value in props.proofPolicies"
                        :key="value"
                        :value="value"
                    >
                        {{ proofPolicyLabel(value) }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.proofPolicy" />
            </div>
            <template v-if="selectedDiscipline?.reportsResults">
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
                            v-for="value in props.gameServerResults"
                            :key="value"
                            :value="value"
                        >
                            {{ gameServerResultsLabel(value) }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.gameServerResults" />
                </div>
                <div
                    v-if="gameServerModeInEffect === 'sides_confirm'"
                    class="grid gap-2"
                >
                    <Label for="game-server-confirm-minutes">{{
                        $t('Minutes the teams have to confirm')
                    }}</Label>
                    <Input
                        id="game-server-confirm-minutes"
                        v-model.number="form.gameServerConfirmMinutes"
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
                        :message="form.errors.gameServerConfirmMinutes"
                    />
                </div>
            </template>
        </CardContent>
    </Card>
</template>
