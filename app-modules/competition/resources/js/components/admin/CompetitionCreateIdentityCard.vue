<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { CompetitionCreateFields } from './competitionForms';

/** The "Identity" card of the new-competition form: brand, event, name, slug, discipline. */
const props = defineProps<{
    competitionForm: InertiaForm<CompetitionCreateFields>;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    disciplines: {
        id: string;
        name: string;
        brandId: string;
        teamSize: number;
    }[];
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.competitionForm;

const eventsForBrand = computed(() =>
    props.events.filter((event) => event.brandId === form.brand_id),
);

const disciplinesForBrand = computed(() =>
    props.disciplines.filter(
        (discipline) => discipline.brandId === form.brand_id,
    ),
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Identity') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="competition-brand">{{ $t('Brand') }}</Label>
                <NativeSelect id="competition-brand" v-model="form.brand_id">
                    <option
                        v-for="brand in props.brands"
                        :key="brand.id"
                        :value="brand.id"
                    >
                        {{ brand.name }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.brand_id" />
            </div>
            <div class="grid gap-2">
                <Label for="competition-event">{{ $t('Event') }}</Label>
                <NativeSelect id="competition-event" v-model="form.eventId">
                    <option value="" disabled>
                        {{ $t('Choose an event') }}
                    </option>
                    <option
                        v-for="event in eventsForBrand"
                        :key="event.id"
                        :value="event.id"
                    >
                        {{ event.name }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.eventId" />
            </div>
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
            <div class="grid gap-2 sm:col-span-2">
                <Label for="competition-discipline">
                    {{ $t('Discipline') }}
                </Label>
                <NativeSelect
                    id="competition-discipline"
                    v-model="form.disciplineId"
                >
                    <option value="" disabled>
                        {{ $t('Choose a discipline') }}
                    </option>
                    <option
                        v-for="discipline in disciplinesForBrand"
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
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Team size, duration hint and draws come from the discipline.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.disciplineId" />
            </div>
        </CardContent>
    </Card>
</template>
