<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { useConfirm } from '@/composables/useConfirm';
import ChainStageCard from '../../notices/ChainStageCard.vue';
import type { MemberInfo } from '../../notices/ChainStageCard.vue';
import {
    addTarget,
    memberError,
    moveStage,
    normaliseStages,
    rememberMember,
    removeTarget,
    stageError,
    toggleBrand,
} from '../../notices/chainStages';
import type { StageDraft } from '../../notices/chainStages';

/**
 * The stage cards of one chain. The page owns the form (its dirty guard and
 * the save), this edits it in place; names of picked members go into `info`.
 */
const props = defineProps<{
    form: InertiaForm<{ delivery: string; stages: StageDraft[] }>;
    info: Record<string, MemberInfo>;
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
    type: string | null;
}>();

const ask = useConfirm();

const form = props.form;
const info = props.info;

const brandIds = computed(() => props.brands.map((brand) => brand.id));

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
</script>

<template>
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
        :delay-error="stageError(form.errors, index, 'delayMinutes')"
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
                (form.stages = addTarget(form.stages, index, 'groupIds', id))
        "
        @remove-group="
            (id) =>
                (form.stages = removeTarget(form.stages, index, 'groupIds', id))
        "
        @add-role="
            (key) =>
                (form.stages = addTarget(form.stages, index, 'roleKeys', key))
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
</template>
