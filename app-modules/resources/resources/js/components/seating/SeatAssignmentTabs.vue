<script setup lang="ts">
/**
 * The tab strip of the seat assignment page (#614): the claims that need an
 * organiser's hand, the row tickets without a seat, the open row tickets. A
 * WAI-ARIA tab list with a roving tabindex and the arrow keys, Home and End —
 * the first thing a keyboard user meets on the page. The page owns the panels
 * (`seat-assignment-panel-{value}`, labelled by `seat-assignment-tab-{value}`)
 * and shows one at a time; the counts are the server's, so a tab says what it
 * holds before it is opened.
 */
// local-type: the tab strip's own UI contract, not backend data
export type SeatAssignmentTab = {
    value: string;
    label: string;
    count?: number;
};

const props = defineProps<{
    tabs: SeatAssignmentTab[];
    modelValue: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

function onKeydown(event: KeyboardEvent, index: number): void {
    const last = props.tabs.length - 1;
    const target: Record<string, number> = {
        ArrowRight: index === last ? 0 : index + 1,
        ArrowLeft: index === 0 ? last : index - 1,
        Home: 0,
        End: last,
    };

    if (!(event.key in target)) {
        return;
    }

    event.preventDefault();
    emit('update:modelValue', props.tabs[target[event.key]].value);
    (event.currentTarget as HTMLElement).parentElement
        ?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
        [target[event.key]]?.focus();
}
</script>

<template>
    <div
        role="tablist"
        :aria-label="$t('Seat assignment sections')"
        class="flex flex-wrap gap-1 border-b border-border"
        data-test="seat-assignment-tabs"
    >
        <button
            v-for="(tab, index) in tabs"
            :id="`seat-assignment-tab-${tab.value}`"
            :key="tab.value"
            type="button"
            role="tab"
            :aria-selected="tab.value === modelValue"
            :aria-controls="`seat-assignment-panel-${tab.value}`"
            :tabindex="tab.value === modelValue ? 0 : -1"
            :data-test="`seat-assignment-tab-${tab.value}`"
            class="-mb-px min-h-11 border-b-2 border-transparent px-3 text-sm text-text-muted hover:text-text aria-selected:border-accent aria-selected:font-medium aria-selected:text-text"
            @click="emit('update:modelValue', tab.value)"
            @keydown="onKeydown($event, index)"
        >
            {{ tab.label }}
            <span v-if="tab.count !== undefined" class="tabular-nums">
                ({{ tab.count }})
            </span>
        </button>
    </div>
</template>
