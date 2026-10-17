<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { reactive } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update as updateEscalation } from '@/routes/admin/support/escalation';
import EscalationStageCard from '../../../components/escalation/EscalationStageCard.vue';
import type { MemberInfo } from '../../../components/escalation/EscalationStageCard.vue';
import {
    addStage,
    moveStage,
    normaliseStages,
    rememberMember,
    memberError,
    removeMember,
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
    })),
});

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
                :delay-error="form.errors[`stages.${index}.delayMinutes`]"
                :members-error="memberError(form.errors, index)"
                @move="
                    (direction) =>
                        (form.stages = normaliseStages(
                            moveStage(form.stages, index, direction),
                        ))
                "
                @remove="removeStage(index)"
                @remove-member="
                    (userId) =>
                        (form.stages = removeMember(form.stages, index, userId))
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
    </div>
</template>
