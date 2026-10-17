<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update as updateEscalation } from '@/routes/admin/support/escalation';
import EscalationGroupsCard from '../../../components/escalation/EscalationGroupsCard.vue';
import EscalationStageCard from '../../../components/escalation/EscalationStageCard.vue';
import type { MemberInfo } from '../../../components/escalation/EscalationStageCard.vue';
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
    toPayload,
} from '../../../components/escalation/escalationStages';
import type { StageDraft } from '../../../components/escalation/escalationStages';

/**
 * Who is paged for a Support request, in which order and after how long
 * (#464). The whole list is saved at once; the order of the cards is the
 * order of the stages.
 */
type Props = {
    stages: Konventix.Support.Data.EscalationStageData[];
    groups: Konventix.Support.Data.EscalationGroupData[];
    roles: Konventix.Support.Data.EscalationRoleData[];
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

const form = useForm<{ stages: StageDraft[] }>({
    stages: props.stages.map((stage) => ({
        key: crypto.randomUUID(),
        delayMinutes: stage.delayMinutes,
        pauseAtNight: stage.pauseAtNight,
        userIds: stage.members.map((member) => member.id),
        groupIds: [...stage.groupIds],
        roleKeys: [...stage.roleKeys],
    })),
});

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
    form.defaults('stages', cloneStages(baseline));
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
        title: trans('Remove escalation stage :n?', { n: String(index + 1) }),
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
    form.transform(() => toPayload(form.stages)).put(updateEscalation().url, {
        preserveScroll: true,
        onSuccess: () => {
            baseline = cloneStages(form.stages);
        },
    });
}
</script>

<template>
    <Head :title="$t('Escalation')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Escalation')"
            :description="
                $t(
                    'Who is notified about a support request, in which order and after how long.',
                )
            "
        />

        <Card v-if="form.stages.length === 0">
            <CardContent class="pt-6 text-sm">
                {{
                    $t(
                        "Without stages the operator's admins are notified at once, and after four hours the desk of the brand, nights not counted. Console reports reach the admins only.",
                    )
                }}
            </CardContent>
        </Card>

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <EscalationStageCard
                v-for="(stage, index) in form.stages"
                :key="stage.key"
                :stage="stage"
                :index="index"
                :count="form.stages.length"
                :info="info"
                :first-min="limits.firstMinDelay"
                :min="limits.minDelay"
                :max="limits.maxDelay"
                :delay-error="stageError(form.errors, index, 'delayMinutes')"
                :members-error="memberError(form.errors, index)"
                :groups="groups"
                :roles="roles"
                :groups-error="stageError(form.errors, index, 'groupIds')"
                :roles-error="stageError(form.errors, index, 'roleKeys')"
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
                @add-member="(hit) => addMember(index, hit)"
                @update:delay-minutes="
                    (value) => (form.stages[index].delayMinutes = value)
                "
                @update:pause-at-night="
                    (value) => (form.stages[index].pauseAtNight = value)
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
                    {{ $t('Add escalation stage') }}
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

        <EscalationGroupsCard :groups="groups" :usage="usage" />
    </div>
</template>
