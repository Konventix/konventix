<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { board as stageBoard } from '@/routes/admin/competition-stages';
import CallToPlayTab from './CallToPlayTab.vue';
import PeopleTab from './PeopleTab.vue';
import PlanTab from './PlanTab.vue';
import TreeTab from './TreeTab.vue';

/**
 * The block modal (board design §7.4). The tab lives in the URL query next
 * to the block (`?block=…&tab=…`), so a desk action's redirect back lands on
 * the same tab. The Tree and People tabs load the stage's desk data when the
 * modal opens and again after every successful visit while it is open. Call
 * to play (Task 30) reads the block prop directly, which the modal already
 * holds, and its own `calls` from the loaded stage.
 */
export type BoardTab = 'plan' | 'tree' | 'people' | 'call';

const open = defineModel<boolean>('open', { required: true });
const tab = defineModel<BoardTab>('tab', { required: true });

const props = defineProps<{
    block: Konventix.Competition.Data.BoardBlockData | null;
    row: Konventix.Competition.Data.BoardRowData | null;
    zone: string | null;
    powers: Konventix.Competition.Data.BoardPowersData;
    focusMatchId?: string | null;
}>();

const stage = ref<Konventix.Competition.Data.BoardStageData | null>(null);
let off: (() => void) | null = null;

const page = usePage();

// A refused plan/schedule/pause write from any tab in this modal (ruling 17)
// comes back on `desk` — the same key `Desk.vue` reads — so it must stay
// visible whichever tab caused it, not just the one that reads its own form
// errors.
const deskError = computed(
    () => (page.props.errors as Record<string, string | undefined>).desk,
);

async function load(): Promise<void> {
    if (props.block === null) {
        return;
    }

    const response = await fetch(stageBoard(props.block.stageId).url, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    stage.value = response.ok
        ? ((await response.json()) as Konventix.Competition.Data.BoardStageData)
        : null;
}

watch(
    [open, () => props.block?.stageId],
    ([isOpen]) => {
        off?.();
        off = null;

        if (isOpen) {
            void load();
            off = router.on('success', () => void load());
        }

        const url = new URL(window.location.href);

        if (isOpen && props.block) {
            url.searchParams.set('block', props.block.stageId);
            url.searchParams.set('tab', tab.value);
        } else {
            url.searchParams.delete('block');
            url.searchParams.delete('tab');
        }

        history.replaceState(history.state, '', url.toString());
    },
    { immediate: true },
);

watch(tab, (value) => {
    const url = new URL(window.location.href);
    url.searchParams.set('tab', value);
    history.replaceState(history.state, '', url.toString());
});

onBeforeUnmount(() => off?.());

const tabs: BoardTab[] = ['plan', 'tree', 'people', 'call'];

/**
 * Translated per tab (TranslationCatalogTest wants a literal `trans()` call
 * for every catalog key, not a dynamic `$t(option.label)` lookup). "Plan" by
 * itself already names Resources' seating plan across modules (ADR-0068), so
 * the schedule tab reuses the existing "Schedule" catalog line instead.
 */
function tabLabel(value: BoardTab): string {
    switch (value) {
        case 'tree':
            return trans('Tree');
        case 'people':
            return trans('People');
        case 'call':
            return trans('Call to play');
        default:
            return trans('Schedule');
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-w-5xl">
            <DialogHeader>
                <DialogTitle
                    >{{ props.row?.name }} ·
                    {{ props.block?.name }}</DialogTitle
                >
            </DialogHeader>

            <InputError :message="deskError" role="alert" />

            <div role="tablist" class="flex gap-1 border-b border-border">
                <button
                    v-for="option in tabs"
                    :id="`board-tab-${option}`"
                    :key="option"
                    type="button"
                    role="tab"
                    class="px-3 py-1 text-sm"
                    :class="
                        tab === option
                            ? 'border-b-2 border-accent text-text'
                            : 'text-text-muted'
                    "
                    :aria-selected="tab === option"
                    :aria-controls="`board-panel-${option}`"
                    @click="tab = option"
                >
                    {{ tabLabel(option) }}
                </button>
            </div>

            <div
                v-if="props.block"
                :id="`board-panel-${tab}`"
                role="tabpanel"
                :aria-labelledby="`board-tab-${tab}`"
                class="max-h-[calc(100dvh-12rem)] overflow-y-auto"
            >
                <PlanTab
                    v-if="tab === 'plan'"
                    :key="props.block.stageId"
                    :block="props.block"
                    :zone="props.zone"
                    :can-manage="props.powers.manageSchedule"
                />
                <template v-else-if="stage">
                    <TreeTab
                        v-if="tab === 'tree'"
                        :data="stage"
                        :focus-match-id="props.focusMatchId"
                    />
                    <PeopleTab
                        v-else-if="tab === 'people'"
                        :people="stage.people"
                    />
                    <CallToPlayTab
                        v-else-if="tab === 'call'"
                        :block="props.block"
                        :calls="stage.calls"
                        :can-manage="props.powers.manageSchedule"
                    />
                </template>
                <p v-else class="text-sm text-text-muted" role="status">
                    {{ $t('Loading…') }}
                </p>
            </div>
        </DialogContent>
    </Dialog>
</template>
