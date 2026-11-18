<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { formatLabel } from '../public/labels';
import type { CompetitionEditFields } from './competitionForms';
import StageSettingsFields from './StageSettingsFields.vue';

/**
 * The "First stage" card of the competition edit form. The format of a drawn
 * bracket is frozen: the matches that exist have its shape, and a redraw is a
 * deliberate act of its own.
 */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionEditFields>;
    stageGenerated: boolean;
    /** How many entries hold a place: the field a Swiss round count is read from (#797). */
    entrants?: number;
    stageFormats: string[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;
</script>

<template>
    <Card id="first-stage" class="scroll-mt-4">
        <CardHeader>
            <CardTitle>{{ $t('First stage') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="stage-name">{{ $t('Stage name') }}</Label>
                <Input id="stage-name" v-model="form.stageName" />
                <InputError :message="form.errors.stageName" />
            </div>
            <div class="grid gap-2">
                <Label for="stage-format">{{ $t('Format') }}</Label>
                <NativeSelect
                    id="stage-format"
                    v-model="form.stageFormat"
                    :disabled="props.stageGenerated"
                >
                    <option
                        v-for="value in props.stageFormats"
                        :key="value"
                        :value="value"
                    >
                        {{ formatLabel(value) }}
                    </option>
                </NativeSelect>
                <p v-if="props.stageGenerated" class="text-xs text-text-muted">
                    {{ $t('The bracket is drawn; its format is frozen.') }}
                </p>
                <InputError :message="form.errors.stageFormat" />
            </div>
            <StageSettingsFields
                :format="form.stageFormat"
                v-model="form.stageSettings"
                :errors="form.errors"
                error-prefix="stageSettings"
                :field-size="props.entrants ?? null"
                :disabled="
                    props.stageGenerated && form.stageFormat !== 'grand_prix'
                "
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
</template>
