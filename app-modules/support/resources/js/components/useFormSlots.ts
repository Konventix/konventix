import { useHttp } from '@inertiajs/vue3';
import type { Ref } from 'vue';
import { ref, watch } from 'vue';

export type FormSlot = { component: string; props: Record<string, unknown> };

/**
 * What other modules contribute above the report form (slot
 * `support.form.before`), fetched when the dialog opens — the same shape and
 * the same failure rule as `useKnownIssues`: a failed fetch resolves to no
 * slots, silently, because a hint must never get between a person and the
 * report. `endpoint` is null on the operator console.
 */
export function useFormSlots(
    open: () => boolean,
    endpoint: () => string | null,
): { slots: Ref<FormSlot[]> } {
    const slots = ref<FormSlot[]>([]);
    const http = useHttp<Record<string, never>, { slots: FormSlot[] }>();

    watch(open, (isOpen) => {
        const url = endpoint();

        if (!isOpen || url === null) {
            slots.value = [];

            return;
        }

        http.get(url, {
            onSuccess: (response) => {
                slots.value = response.slots ?? [];
            },
        }).catch(() => {
            slots.value = [];
        });
    });

    return { slots };
}
