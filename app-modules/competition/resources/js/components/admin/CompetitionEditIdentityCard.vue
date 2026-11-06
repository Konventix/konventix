<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { CompetitionEditFields } from './competitionForms';

/** The "Identity" card of the competition edit form. */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionEditFields>;
    events: { id: string; name: string; brandId: string }[];
    disciplines: Konventix.Competition.Data.DisciplineOptionData[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Identity') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="competition-name">{{ $t('Name') }}</Label>
                <Input id="competition-name" v-model="form.name" />
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="competition-slug">{{ $t('Slug') }}</Label>
                <Input id="competition-slug" v-model="form.slug" />
                <InputError :message="form.errors.slug" />
            </div>
            <div class="grid gap-2">
                <Label for="competition-event">{{ $t('Event') }}</Label>
                <NativeSelect id="competition-event" v-model="form.eventId">
                    <option
                        v-for="event in props.events"
                        :key="event.id"
                        :value="event.id"
                    >
                        {{ event.name }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Frozen once teams have entered — teams belong to one event.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.eventId" />
            </div>
            <div class="grid gap-2">
                <Label for="competition-discipline">
                    {{ $t('Discipline') }}
                </Label>
                <NativeSelect
                    id="competition-discipline"
                    v-model="form.disciplineId"
                >
                    <option
                        v-for="discipline in props.disciplines"
                        :key="discipline.id"
                        :value="discipline.id"
                    >
                        {{
                            $t(':name (:size per team)', {
                                name: discipline.name,
                                size: String(discipline.teamSize),
                            })
                        }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.disciplineId" />
            </div>
            <div class="grid gap-2 sm:col-span-2">
                <Label for="competition-description">
                    {{ $t('Description') }}
                </Label>
                <textarea
                    id="competition-description"
                    v-model="form.description"
                    rows="4"
                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                />
                <p class="text-xs text-text-muted">
                    {{ $t('Markdown. Shown on the public competition page.') }}
                </p>
                <InputError :message="form.errors.description" />
            </div>
            <div class="grid gap-2 sm:col-span-2">
                <Label for="competition-rules">{{ $t('Rules') }}</Label>
                <textarea
                    id="competition-rules"
                    v-model="form.rules"
                    rows="6"
                    class="rounded-md border border-border bg-surface px-3 py-2 text-sm"
                />
                <InputError :message="form.errors.rules" />
            </div>
        </CardContent>
    </Card>
</template>
