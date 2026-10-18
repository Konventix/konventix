import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';

/**
 * Whether an event of the dashboard's selection is running (#503): some
 * entry of the shared `admin.selection.running` (every running event of the
 * operator) belongs to the picked brand — or to any brand when the pick is
 * "All brands". The live zones poll only while this holds.
 */
export function useSelectedEventRunning(): ComputedRef<boolean> {
    const selection = useConsoleSelection();

    return computed(() => {
        const current = selection.value;

        if (!current) {
            return false;
        }

        return current.running.some(
            (event) =>
                current.brandId === null || event.brandId === current.brandId,
        );
    });
}
