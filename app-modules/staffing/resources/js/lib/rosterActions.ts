import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

/**
 * The shift the roster's last button press was about. A refusal comes back
 * as the page's `errors` (`shift`, `role`, `assignment`, `userId`), which
 * carry no shift id of their own, so the panel that pressed shows them and
 * every other panel stays quiet. Written only by a click, never during a
 * server render.
 */
export const actingShift = ref<string | null>(null);

/**
 * One roster action: a POST that keeps the scroll position (and, being a
 * POST, the page's state — expanded rows stay open). Success is the
 * server's flash toast; a refusal is an error under the fields above.
 */
export function rosterAction(
    shiftId: string,
    url: string,
    data: Record<string, string> = {},
    options: {
        onSuccess?: () => void;
        onError?: () => void;
        onFinish?: () => void;
    } = {},
): void {
    actingShift.value = shiftId;
    router.post(url, data, { preserveScroll: true, ...options });
}
