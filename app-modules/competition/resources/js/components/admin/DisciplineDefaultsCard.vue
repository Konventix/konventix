<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { DisciplineFormFields } from './disciplineForm';

/**
 * The "Contest defaults" card of the discipline form. Team size freezes once a
 * competition runs this discipline; `UpdateDiscipline` is the authority and
 * refuses it server-side, the form only disables what it can see.
 *
 * `engineAccount` is the account the selected game mode places players by
 * (its `requiredAccount` capability, D-GOP-31). A weaker rule stays
 * saveable, for walk-ins the desk configures anyway, but says so.
 */
const props = defineProps<{
    disciplineForm: InertiaForm<DisciplineFormFields>;
    frozen: boolean;
    linkedProviders: { value: string; label: string }[];
    engineAccount?: string | null;
}>();
// The form is the page's to mutate; this card only binds its own fields.
const form = props.disciplineForm;
const weakerThanEngine = computed(
    () =>
        (props.engineAccount ?? null) !== null &&
        form.requiresLinkedProvider !== props.engineAccount,
);
const engineAccountLabel = computed(
    () =>
        props.linkedProviders.find(
            (provider) => provider.value === props.engineAccount,
        )?.label ??
        props.engineAccount ??
        '',
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Contest defaults') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="grid gap-2">
                <Label for="discipline-team-size">{{ $t('Team size') }}</Label>
                <Input
                    id="discipline-team-size"
                    v-model.number="form.teamSize"
                    type="number"
                    min="1"
                    :disabled="props.frozen"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            '1 is a solo contest — a team of one. A roster below this is held as incomplete until signup closes.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.teamSize" />
            </div>
            <div class="grid gap-2">
                <Label for="discipline-minutes">
                    {{ $t('Average match minutes') }}
                </Label>
                <Input
                    id="discipline-minutes"
                    v-model.number="form.avgMatchMinutes"
                    type="number"
                    min="1"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'The duration hint the schedule reads; nothing enforces it.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.avgMatchMinutes" />
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="form.allowDraws"
                    type="checkbox"
                    class="size-4 rounded border-border"
                />
                {{ $t('Draws are possible') }}
            </label>
            <InputError :message="form.errors.allowDraws" />
            <div class="grid gap-2">
                <Label for="discipline-linked-provider">
                    {{ $t('Required linked account') }}
                </Label>
                <NativeSelect
                    id="discipline-linked-provider"
                    v-model="form.requiresLinkedProvider"
                >
                    <option :value="null">{{ $t('None') }}</option>
                    <option
                        v-for="provider in props.linkedProviders"
                        :key="provider.value"
                        :value="provider.value"
                    >
                        {{ provider.label }}
                    </option>
                </NativeSelect>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Everyone who enters or joins a team must have linked this account. Switching it on does not touch teams that are already in; it applies to the next entry or join.',
                        )
                    }}
                </p>
                <p
                    v-if="weakerThanEngine"
                    class="text-xs text-warning"
                    data-test="linked-provider-weaker"
                >
                    {{
                        $t(
                            'The game places players by their :provider account. Players without one can still enter; the desk then has to start their match with "Set up anyway".',
                            { provider: engineAccountLabel },
                        )
                    }}
                </p>
                <InputError :message="form.errors.requiresLinkedProvider" />
            </div>
        </CardContent>
    </Card>
</template>
