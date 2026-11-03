<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    index as chainsIndex,
    update as updateChain,
} from '@/routes/admin/notifications/chains';
import { index as onCallIndex } from '@/routes/admin/notifications/on-call';
import ChainStageCard from '../../../../components/notices/ChainStageCard.vue';
import type { MemberInfo } from '../../../../components/notices/ChainStageCard.vue';
import {
    addStage,
    addTarget,
    dropGroup,
    groupUsage,
    moveStage,
    normaliseStages,
    rememberMember,
    memberError,
    stageError,
    removeTarget,
    toggleBrand,
    toPayload,
} from '../../../../components/notices/chainStages';
import type { StageDraft } from '../../../../components/notices/chainStages';
import NoticeGroupsCard from '../../../../components/notices/NoticeGroupsCard.vue';

/**
 * Notifications → Chains (#649 AP3, D-NTF-01..05): for one notice type at a
 * time, how it is delivered and who is paged, in which order and after how
 * long — Support's escalation page (#464, #495), generalised, plus the brand
 * filter (D-NTF-03) and the on-call target (D-NTF-10). The whole chain is
 * saved at once with its delivery mode; the order of the cards is the order
 * of the stages. While a type has no chain, its default chain applies and is
 * shown in words.
 */
type Props = {
    types: Konventix.Messaging.Data.NoticeTypeOptionData[];
    type: string | null;
    delivery: Konventix.Messaging.Notices.NoticeDelivery | null;
    deliveries: { value: string; label: string }[];
    stages: Konventix.Messaging.Data.ChainStageData[];
    defaultStages: Konventix.Messaging.Data.DefaultChainStageData[];
    groups: Konventix.Messaging.Data.NoticeGroupData[];
    roles: Konventix.Messaging.Data.ChainRoleData[];
    brands: { id: string; name: string }[];
    limits: {
        firstMinDelay: number;
        minDelay: number;
        maxDelay: number;
        maxStages: number;
        secondDefault: number;
        laterDefault: number;
    };
};

const props = defineProps<Props>();
const ask = useConfirm();

const info = reactive<Record<string, MemberInfo>>({});

for (const stage of props.stages) {
    for (const member of stage.members) {
        info[member.id] = {
            name: member.name,
            email: member.email,
            lacksAccess: member.lacksAccess,
        };
    }
}

const form = useForm<{ delivery: string; stages: StageDraft[] }>({
    delivery: props.delivery ?? 'chain',
    stages: props.stages.map((stage) => ({
        key: crypto.randomUUID(),
        delayMinutes: stage.delayMinutes,
        pauseAtNight: stage.pauseAtNight,
        userIds: stage.members.map((member) => member.id),
        groupIds: [...stage.groupIds],
        roleKeys: [...stage.roleKeys],
        brandIds: stage.brandIds === null ? null : [...stage.brandIds],
        includesOnCall: stage.includesOnCall,
    })),
});

const brandIds = computed(() => props.brands.map((brand) => brand.id));

/** Another type is another page: the guard asks before a dirty draft is left. */
function pickType(event: Event): void {
    const key = (event.target as HTMLSelectElement).value;

    if (key !== '' && key !== props.type) {
        router.get(chainsIndex({ query: { type: key } }).url);
    }
}

/**
 * What the form was last saved (or loaded) as: the form's own defaults cannot
 * be read back, and a group deleted behind a dirty draft has to leave them
 * too, or reverting the edits never makes the form clean again.
 */
let baseline: StageDraft[] = cloneStages(form.stages);

function cloneStages(stages: readonly StageDraft[]): StageDraft[] {
    return JSON.parse(JSON.stringify(stages)) as StageDraft[];
}

useUnsavedChanges(() => form.isDirty);

function addMember(
    index: number,
    hit: { id: string; name: string; email: string; lacksAccess?: string[] },
): void {
    Object.assign(info, rememberMember(info, hit));

    if (!form.stages[index].userIds.includes(hit.id)) {
        form.stages[index].userIds.push(hit.id);
    }
}

const usage = computed<Record<string, number>>(() =>
    Object.fromEntries(
        props.groups.map((group) => [
            group.id,
            groupUsage(form.stages, group.id),
        ]),
    ),
);

function onGroupDeleted(id: string): void {
    baseline = dropGroup(baseline, id);
    form.stages = dropGroup(form.stages, id);
    form.defaults({ delivery: form.delivery, stages: cloneStages(baseline) });
}

/**
 * Inertia swaps the page before a delete's `onSuccess` runs, so the editor
 * that asked is already gone and cannot report it: watch the list instead.
 */
watch(
    () => props.groups.map((group) => group.id),
    (ids, before) => {
        for (const id of before) {
            if (!ids.includes(id)) {
                onGroupDeleted(id);
            }
        }
    },
);

async function removeStage(index: number): Promise<void> {
    const confirmed = await ask({
        title: trans('Remove stage :n?', { n: String(index + 1) }),
        confirmLabel: trans('Remove'),
        destructive: true,
    });

    if (confirmed) {
        form.stages = normaliseStages(
            form.stages.filter((_, position) => position !== index),
        );
    }
}

function submit(): void {
    if (props.type === null) {
        return;
    }

    form.transform(() => toPayload(form.delivery, form.stages)).put(
        updateChain(props.type).url,
        {
            preserveScroll: true,
            onSuccess: () => {
                baseline = cloneStages(form.stages);
                form.defaults();
            },
        },
    );
}
</script>

<template>
    <Head :title="$t('Notification chains')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Notification chains')"
            :description="
                $t(
                    'For each kind of notice: how it is delivered, and who is notified in which order and after how long.',
                )
            "
        >
            <Button as-child variant="outline">
                <Link :href="onCallIndex().url">{{ $t('On call') }}</Link>
            </Button>
        </AdminPageHeader>

        <Card v-if="props.types.length === 0">
            <CardContent class="pt-6 text-sm">
                {{ $t('No module raises notices yet.') }}
            </CardContent>
        </Card>

        <template v-else>
            <div class="grid max-w-md gap-2">
                <Label for="notice-type">{{ $t('Notice type') }}</Label>
                <NativeSelect
                    id="notice-type"
                    :model-value="props.type ?? ''"
                    @change="pickType"
                >
                    <option
                        v-for="option in props.types"
                        :key="option.key"
                        :value="option.key"
                    >
                        {{ option.label }}
                    </option>
                </NativeSelect>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="submit">
                <div class="grid max-w-md gap-2">
                    <Label for="notice-delivery">{{ $t('Delivery') }}</Label>
                    <NativeSelect id="notice-delivery" v-model="form.delivery">
                        <option
                            v-for="option in props.deliveries"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                    <p class="text-xs text-text-muted">
                        {{
                            form.delivery === 'daily_summary'
                                ? $t(
                                      'Recorded and reported once a day at 08:00 to the people of stage 1.',
                                  )
                                : form.delivery === 'in_app_only'
                                  ? $t(
                                        'The people of stage 1 see it in their inbox at once; no mail, no further stage.',
                                    )
                                  : form.delivery === 'off'
                                    ? $t('Nothing is recorded or sent.')
                                    : $t(
                                          'Stage 1 at once or after its delay, the next stages while nobody reacts.',
                                      )
                        }}
                    </p>
                    <InputError :message="form.errors.delivery" />
                </div>

                <Card v-if="form.stages.length === 0">
                    <CardHeader>
                        <CardTitle>{{ $t('Default chain') }}</CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-2 text-sm">
                        <p v-if="props.defaultStages.length === 0">
                            {{
                                $t(
                                    'This notice type has no default chain: without stages it reaches nobody.',
                                )
                            }}
                        </p>
                        <p
                            v-for="stage in props.defaultStages"
                            :key="stage.position"
                        >
                            <span class="font-medium">{{
                                $t('Stage :n', { n: String(stage.position) })
                            }}</span>
                            ·
                            {{
                                stage.delayMinutes === 0
                                    ? $t('at once')
                                    : $t('after :minutes minutes', {
                                          minutes: String(stage.delayMinutes),
                                      })
                            }}
                            <template v-if="stage.pauseAtNight">
                                · {{ $t('nights not counted') }}
                            </template>
                            · {{ stage.targets.join(', ') }}
                            <template v-if="stage.brandOnly">
                                ·
                                {{ $t('only for notices of a brand') }}
                            </template>
                        </p>
                    </CardContent>
                </Card>

                <ChainStageCard
                    v-for="(stage, index) in form.stages"
                    :key="stage.key"
                    :stage="stage"
                    :index="index"
                    :count="form.stages.length"
                    :info="info"
                    :first-min="limits.firstMinDelay"
                    :min="limits.minDelay"
                    :max="limits.maxDelay"
                    :delay-error="
                        stageError(form.errors, index, 'delayMinutes')
                    "
                    :members-error="memberError(form.errors, index)"
                    :groups="groups"
                    :roles="roles"
                    :brands="brands"
                    :type="props.type ?? ''"
                    :groups-error="stageError(form.errors, index, 'groupIds')"
                    :roles-error="stageError(form.errors, index, 'roleKeys')"
                    :brands-error="stageError(form.errors, index, 'brandIds')"
                    :targets-error="stageError(form.errors, index, 'targets')"
                    @move="
                        (direction) =>
                            (form.stages = normaliseStages(
                                moveStage(form.stages, index, direction),
                            ))
                    "
                    @remove="removeStage(index)"
                    @remove-member="
                        (userId) =>
                            (form.stages = removeTarget(
                                form.stages,
                                index,
                                'userIds',
                                userId,
                            ))
                    "
                    @add-group="
                        (id) =>
                            (form.stages = addTarget(
                                form.stages,
                                index,
                                'groupIds',
                                id,
                            ))
                    "
                    @remove-group="
                        (id) =>
                            (form.stages = removeTarget(
                                form.stages,
                                index,
                                'groupIds',
                                id,
                            ))
                    "
                    @add-role="
                        (key) =>
                            (form.stages = addTarget(
                                form.stages,
                                index,
                                'roleKeys',
                                key,
                            ))
                    "
                    @remove-role="
                        (key) =>
                            (form.stages = removeTarget(
                                form.stages,
                                index,
                                'roleKeys',
                                key,
                            ))
                    "
                    @toggle-brand="
                        (brandId) =>
                            (form.stages = toggleBrand(
                                form.stages,
                                index,
                                brandId,
                                brandIds,
                            ))
                    "
                    @add-member="(hit) => addMember(index, hit)"
                    @update:delay-minutes="
                        (value) => (form.stages[index].delayMinutes = value)
                    "
                    @update:pause-at-night="
                        (value) => (form.stages[index].pauseAtNight = value)
                    "
                    @update:includes-on-call="
                        (value) => (form.stages[index].includesOnCall = value)
                    "
                />

                <p v-if="form.errors.stages" class="text-sm text-destructive">
                    {{ form.errors.stages }}
                </p>

                <div class="flex flex-wrap items-center gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.stages.length >= limits.maxStages"
                        @click="form.stages = addStage(form.stages)"
                    >
                        {{ $t('Add a stage') }}
                    </Button>
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                        >{{ $t('Unsaved changes') }}</span
                    >
                </div>
            </form>

            <NoticeGroupsCard
                :groups="groups"
                :usage="usage"
                :type="props.type"
            />
        </template>
    </div>
</template>
