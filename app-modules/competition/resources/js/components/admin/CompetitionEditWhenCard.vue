<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { priorityLabel } from '../public/labels';
import CompetitionDeadlineField from './CompetitionDeadlineField.vue';
import type { CompetitionEditFields } from './competitionForms';
import SignupCloseSuggestion from './SignupCloseSuggestion.vue';

/** The "When" card of the competition edit form: signup window, start, deadline. */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionEditFields>;
    /** Event ULID => its start as an instant, for the signup-close suggestion (D-CMP-42). */
    eventStarts: Record<string, string>;
    priorities: string[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;
</script>

<template>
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
                :event-start="props.eventStarts[form.eventId] ?? null"
                :current="form.signupClosesAt"
                @use="(value: string) => (form.signupClosesAt = value)"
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
            <div class="grid gap-2">
                <Label for="competition-priority">{{ $t('Priority') }}</Label>
                <NativeSelect id="competition-priority" v-model="form.priority">
                    <option
                        v-for="value in props.priorities"
                        :key="value"
                        :value="value"
                    >
                        {{ priorityLabel(value) }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Sets the order on the tournament board: high first, then by start. Nothing else follows it.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.priority" />
            </div>
        </CardContent>
    </Card>
</template>
