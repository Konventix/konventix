import { computed, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { moveDown, moveUp } from './order';

/**
 * A console list the editor reorders locally and saves with one button.
 * `source` is the server's order (the prop); `ids` is what the editor made
 * of it; `dirty` says they differ. A reload with a new server order resets
 * the local one.
 */
export function useOrderedList<T extends { id: string }>(source: () => T[]) {
    const ids: Ref<string[]> = ref(source().map((row) => row.id));

    watch(
        () => source().map((row) => row.id),
        (next) => {
            ids.value = next;
        },
    );

    const rows = computed<T[]>(() => {
        const byId = new Map(source().map((row) => [row.id, row]));

        return ids.value.flatMap((id) => byId.get(id) ?? []);
    });

    const dirty = computed(
        () =>
            ids.value.join(',') !==
            source()
                .map((row) => row.id)
                .join(','),
    );

    return {
        ids,
        rows,
        dirty,
        up: (id: string) => {
            ids.value = moveUp(ids.value, ids.value.indexOf(id));
        },
        down: (id: string) => {
            ids.value = moveDown(ids.value, ids.value.indexOf(id));
        },
        indexOf: (id: string) => ids.value.indexOf(id),
    };
}
