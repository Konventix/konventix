<script setup lang="ts">
import { CircleAlert, Lock } from '@lucide/vue';
import { computed } from 'vue';
import { elementKindLabel } from '../labels';
import { rowTags } from '../rowLabels';
import type { PlanElement } from './document';
import { childrenIndex } from './document';
import { rowMembers } from './rowOrder';
import type { PlanStore } from './usePlanStore';

/**
 * The second navigation next to the canvas (LanCore lesson: a container has
 * no reliable hit area, so the list is how you reach a group or a zone).
 * Buttons with `aria-pressed` carry the selection, so the whole tree is a
 * keyboard path (.ai/rules/js.md).
 */
const props = defineProps<{
    store: PlanStore;
    /** Which rows a row claim holds (ADR-0090), by row id. */
    rowStates?: Record<string, Konventix.Resources.Data.SeatRowStateData>;
}>();

const store = props.store;

// local-type: a tree row the component derives from the plan document
type Row = { element: PlanElement; depth: number };

const rows = computed<Row[]>(() => {
    const index = childrenIndex(store.document.value);
    const out: Row[] = [];

    const walk = (parentId: string | null, depth: number): void => {
        for (const element of index.get(parentId) ?? []) {
            out.push({ element, depth });
            walk(element.id, depth + 1);
        }
    };

    walk(null, 0);

    return out;
});

function title(element: PlanElement): string {
    return (
        element.label ??
        element.ref ??
        element.text ??
        elementKindLabel(element.kind)
    );
}

/**
 * The rows of the plan (ADR-0090) as a list of their own: a row is no
 * element of the tree, and this is the keyboard path to selecting one — a
 * button per row, `aria-pressed` while exactly its places are selected.
 */
const seatRows = computed(() =>
    store.document.value.seatRows.map((row) => {
        const members = rowMembers(store.document.value, row.id);

        return {
            row,
            count: members.length,
            tags: rowTags(
                row.groupsOnly,
                props.rowStates?.[row.id]?.state ?? null,
            ),
            pressed:
                members.length > 0 &&
                members.length === store.selection.value.length &&
                members.every((member) =>
                    store.selection.value.includes(member.id),
                ),
        };
    }),
);

function onClick(element: PlanElement, event: MouseEvent): void {
    if (event.shiftKey) {
        store.toggleSelected(element.id);
    } else {
        store.select([element.id]);
    }
}
</script>

<template>
    <nav
        :aria-label="$t('Plan elements')"
        class="flex h-full flex-col overflow-y-auto"
    >
        <p v-if="rows.length === 0" class="p-3 text-sm text-text-muted">
            {{
                $t(
                    'No elements yet. Add a group, or press S and click the floor to place a seat.',
                )
            }}
        </p>
        <ul v-else class="flex flex-col py-1">
            <li v-for="row in rows" :key="row.element.id">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 py-1 pr-2 text-left text-sm text-text hover:bg-subtle aria-pressed:bg-accent/15"
                    :style="{ paddingLeft: `${0.5 + row.depth}rem` }"
                    :aria-pressed="
                        store.selection.value.includes(row.element.id)
                    "
                    @click="onClick(row.element, $event)"
                >
                    <span
                        class="w-16 shrink-0 text-xs text-text-muted uppercase"
                        >{{ elementKindLabel(row.element.kind) }}</span
                    >
                    <span class="truncate">{{ title(row.element) }}</span>
                    <Lock
                        v-if="row.element.locked"
                        class="ml-auto size-3 shrink-0 text-text-muted"
                        :aria-label="$t('Locked')"
                    />
                    <CircleAlert
                        v-if="row.element.blocked"
                        class="size-3 shrink-0 text-warning"
                        :aria-label="$t('Blocked')"
                    />
                </button>
            </li>
        </ul>
        <section
            v-if="seatRows.length > 0"
            class="border-t border-border py-1"
            :aria-label="$t('Rows')"
            data-plan-row-list
        >
            <h2
                class="px-2 py-1 text-xs font-semibold text-text-muted uppercase"
            >
                {{ $t('Rows') }}
            </h2>
            <ul class="flex flex-col">
                <li v-for="entry in seatRows" :key="entry.row.id">
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 py-1 pr-2 pl-2 text-left text-sm text-text hover:bg-subtle aria-pressed:bg-accent/15"
                        :aria-pressed="entry.pressed"
                        @click="store.selectRow(entry.row.id)"
                    >
                        <span class="truncate">{{ entry.row.label }}</span>
                        <span class="ml-auto shrink-0 text-xs text-text-muted"
                            >{{
                                $tChoice(
                                    '{1} :count place|[0,*] :count places',
                                    entry.count,
                                )
                            }}
                            <template v-if="entry.tags.length > 0"
                                >· {{ entry.tags.join(' · ') }}</template
                            ></span
                        >
                    </button>
                </li>
            </ul>
        </section>
    </nav>
</template>
