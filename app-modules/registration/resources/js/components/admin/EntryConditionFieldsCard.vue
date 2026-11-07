<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { assertionTextBudget } from '../entryConditions';
/**
 * The sentence a registrant ticks, its key, event, document hint and internal
 * note. The character budget beside the text is computed here from the model.
 */
const key = defineModel<string>('key', { required: true });
const name = defineModel<string>('name', { required: true });
const eventId = defineModel<string | null>('eventId', { required: true });
const assertionText = defineModel<string>('assertionText', {
    required: true,
});
const documentHint = defineModel<string | null>('documentHint', {
    required: true,
});
const description = defineModel<string | null>('description', {
    required: true,
});

defineProps<{
    events: { id: string; name: string }[];
    errors: Partial<Record<string, string>>;
}>();

const budget = computed(() => assertionTextBudget(assertionText.value));
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('The condition') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="condition-key">{{ $t('Key') }}</Label>
                    <Input id="condition-key" v-model="key" />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Travels to the door and onto the ticket. Changing it changes what the door reads.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.key" />
                </div>

                <div class="grid gap-2">
                    <Label for="condition-name">{{ $t('Name') }}</Label>
                    <Input id="condition-name" v-model="name" />
                    <InputError :message="errors.name" />
                </div>
            </div>

            <div class="grid gap-2">
                <Label for="condition-event">{{ $t('Event') }}</Label>
                <NativeSelect id="condition-event" v-model="eventId">
                    <option :value="null">
                        {{ $t('Every event of this brand') }}
                    </option>
                    <option
                        v-for="event in events"
                        :key="event.id"
                        :value="event.id"
                    >
                        {{ event.name }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Leave it on “every event” unless this is a one-off.',
                        )
                    }}
                </p>
                <InputError :message="errors.eventId" />
            </div>

            <div class="grid gap-2">
                <Label for="condition-assertion">
                    {{ $t('What the registrant confirms') }}
                </Label>
                <textarea
                    id="condition-assertion"
                    v-model="assertionText"
                    rows="3"
                    aria-describedby="condition-assertion-budget"
                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                />
                <p
                    id="condition-assertion-budget"
                    class="text-xs"
                    :class="
                        budget.overBudget ? 'text-danger' : 'text-text-muted'
                    "
                >
                    {{
                        $t(
                            ':length of :max characters. Keep it to one sentence somebody will actually read beside a checkbox.',
                            {
                                length: String(budget.length),
                                max: String(budget.max),
                            },
                        )
                    }}
                </p>
                <InputError :message="errors.assertionText" />
            </div>

            <div class="grid gap-2">
                <Label for="condition-hint">{{ $t('Document hint') }}</Label>
                <Input
                    id="condition-hint"
                    v-model="documentHint"
                    :placeholder="
                        $t('Valid student ID or enrolment certificate.')
                    "
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Shown under the checkbox and printed on the ticket, so nobody arrives without it.',
                        )
                    }}
                </p>
                <InputError :message="errors.documentHint" />
            </div>

            <div class="grid gap-2">
                <Label for="condition-description">
                    {{ $t('Internal note') }}
                </Label>
                <textarea
                    id="condition-description"
                    v-model="description"
                    rows="2"
                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'For whoever edits a registration type later. Never shown to a registrant.',
                        )
                    }}
                </p>
                <InputError :message="errors.description" />
            </div>
        </CardContent>
    </Card>
</template>
