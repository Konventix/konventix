<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { checkInModeLabel } from '../public/labels';
import type { CompetitionEditFields } from './competitionForms';

/** The "Check-in" card of the competition edit form. */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionEditFields>;
    checkInModes: string[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Check-in') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="check-in-mode">{{ $t('Mode') }}</Label>
                <NativeSelect id="check-in-mode" v-model="form.checkInMode">
                    <option
                        v-for="value in props.checkInModes"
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
                    {{ $t('Self-service opens (minutes before start)') }}
                </Label>
                <Input
                    id="check-in-minutes"
                    v-model.number="form.checkInOpensMinutesBefore"
                    type="number"
                    min="0"
                />
                <InputError :message="form.errors.checkInOpensMinutesBefore" />
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="form.requiresEventCheckIn"
                    type="checkbox"
                    class="size-4 rounded border-border"
                />
                {{ $t('Every roster member must be through the event door') }}
            </label>
            <InputError :message="form.errors.requiresEventCheckIn" />
        </CardContent>
    </Card>
</template>
