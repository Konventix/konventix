<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { destroy as destroyStage } from '@/routes/admin/competition-stages';
import { store as storeStage } from '@/routes/admin/competitions/stages';
import { formatLabel } from '../public/labels';
import StageSettingsFields from './StageSettingsFields.vue';

/**
 * The competition's stages in running order (board design §9.3): a group
 * stage into playoffs is two rows. "Add stage" appends one; an undrawn later
 * stage can be removed. How many advance is asked here but stored on the
 * stage before (ruling 2 of the board plan).
 *
 * `canManage` comes from the controller's own `Gate::allows(ManageCompetitions)`
 * — the same capability the store/destroy routes authorize — never hard-coded,
 * so a viewer without it sees the list but neither the remove buttons nor the
 * add form.
 *
 * The add form starts collapsed (#679): open under the list it read as the
 * first stage's own settings, which live in the competition's "First stage"
 * card and are saved with the page. A successful add collapses it again; a
 * validation error leaves it open with its errors.
 *
 * The advance count of the **last** stage is not shown: it is written when a
 * stage is added behind it and read only by the stage after it, so on the
 * last stage it is either nothing or a leftover (removing a stage does not
 * clear it) and would read as a setting of this stage.
 */
const props = defineProps<{
    competitionId: string;
    stages: Konventix.Competition.Data.StageRowData[];
    formats: string[];
    canManage: boolean;
}>();

const form = useForm({
    name: '',
    format: 'single_elimination',
    entrySource: 'previous_stage',
    advanceCount: 4 as number | null,
    settings: null as Konventix.Competition.Data.StageData['settings'],
});

const adding = ref(false);

function add(): void {
    form.post(storeStage(props.competitionId).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            adding.value = false;
        },
    });
}

function cancel(): void {
    form.reset();
    form.clearErrors();
    adding.value = false;
}

function remove(stage: Konventix.Competition.Data.StageRowData): void {
    router.delete(destroyStage(stage.id).url, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Stages') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <ol class="flex flex-col gap-2">
                <li
                    v-for="(stage, index) in props.stages"
                    :key="stage.id"
                    class="flex items-center justify-between gap-3 rounded-md border border-border px-3 py-2 text-sm"
                >
                    <span>
                        {{ stage.sequence }}. {{ stage.name }} ·
                        {{ formatLabel(stage.format) }}
                        <template
                            v-if="
                                stage.advanceCount !== null &&
                                index < props.stages.length - 1
                            "
                        >
                            ·
                            {{
                                $t(':count advance', {
                                    count: String(stage.advanceCount),
                                })
                            }}
                        </template>
                        <span
                            v-if="stage.sequence === 1"
                            class="block text-xs text-muted-foreground"
                        >
                            {{ $t('Its settings are above, under') }}
                            <a href="#first-stage" class="underline">{{
                                $t('First stage')
                            }}</a
                            >.
                        </span>
                    </span>
                    <Button
                        v-if="
                            props.canManage &&
                            stage.sequence > 1 &&
                            !stage.generated
                        "
                        size="sm"
                        variant="outline"
                        @click="remove(stage)"
                    >
                        {{ $t('Remove stage') }}
                    </Button>
                </li>
            </ol>

            <Button
                v-if="props.canManage && !adding"
                type="button"
                variant="outline"
                class="self-start"
                @click="adding = true"
            >
                {{ $t('Add another stage') }}
            </Button>

            <form
                v-if="props.canManage && adding"
                class="grid gap-3 md:grid-cols-4"
                novalidate
                @submit.prevent="add"
            >
                <div class="md:col-span-4">
                    <h3 class="text-sm font-medium">
                        {{ $t('Add another stage') }}
                    </h3>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Adds a stage after the last one. The stages above stay as they are.',
                            )
                        }}
                    </p>
                </div>
                <div class="flex flex-col gap-1">
                    <Label for="new-stage-name">{{ $t('Stage name') }}</Label>
                    <Input id="new-stage-name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="flex flex-col gap-1">
                    <Label for="new-stage-format">{{ $t('Format') }}</Label>
                    <NativeSelect
                        id="new-stage-format"
                        v-model="form.format"
                        class="h-8 px-2"
                    >
                        <option
                            v-for="format in props.formats"
                            :key="format"
                            :value="format"
                        >
                            {{ formatLabel(format) }}
                        </option>
                    </NativeSelect>
                </div>
                <div class="flex flex-col gap-1">
                    <Label for="new-stage-entry">{{ $t('Field') }}</Label>
                    <NativeSelect
                        id="new-stage-entry"
                        v-model="form.entrySource"
                        class="h-8 px-2"
                    >
                        <option value="previous_stage">
                            {{ $t('Who advanced from the previous stage') }}
                        </option>
                        <option value="signup">
                            {{ $t('The entrants who signed up') }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.entrySource" />
                </div>
                <div class="flex flex-col gap-1">
                    <Label for="new-stage-advance">{{
                        $t('How many advance')
                    }}</Label>
                    <Input
                        id="new-stage-advance"
                        v-model.number="form.advanceCount"
                        type="number"
                        min="2"
                    />
                    <InputError :message="form.errors.advanceCount" />
                </div>
                <div class="md:col-span-4">
                    <StageSettingsFields
                        v-model="form.settings"
                        :format="form.format"
                        :errors="form.errors"
                    />
                </div>
                <div class="flex gap-2 md:col-span-4">
                    <Button type="submit" :disabled="form.processing">{{
                        $t('Add stage')
                    }}</Button>
                    <Button type="button" variant="ghost" @click="cancel">{{
                        $t('Cancel')
                    }}</Button>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
