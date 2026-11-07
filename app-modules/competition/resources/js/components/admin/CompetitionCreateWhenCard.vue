<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import DateTimeField from '@/components/datetime/DateTimeField.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type { CompetitionCreateFields } from './competitionForms';
import SignupCloseSuggestion from './SignupCloseSuggestion.vue';

/**
 * The "When" card of the new-competition form. Typing or accepting a signup
 * close is reported as `signupClose` so the page can stop prefilling it.
 */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionCreateFields>;
    /** The chosen event's start as an instant, for the signup-close suggestion (D-CMP-42). */
    eventStart: string | null;
}>();

defineEmits<{ signupClose: [value: string] }>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('When') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Leave a signup bound empty for no bound. While the competition is published, the window alone decides whether anybody can enter.',
                    )
                }}
            </p>

            <DateTimeField
                id="competition-signup-opens"
                v-model="form.signupOpensAt"
                :label="$t('Signup opens')"
                :error="form.errors.signupOpensAt"
            />
            <DateTimeField
                id="competition-signup-closes"
                :model-value="form.signupClosesAt"
                :label="$t('Signup closes')"
                :error="form.errors.signupClosesAt"
                @update:model-value="$emit('signupClose', $event)"
            />
            <SignupCloseSuggestion
                :event-start="props.eventStart"
                :current="form.signupClosesAt"
                @use="$emit('signupClose', $event)"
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
        </CardContent>
    </Card>
</template>
