import { createConfirmQueue } from '@/lib/confirmQueue';
import type { ConfirmOptions } from '@/lib/confirmQueue';

/** Module state: one host per page renders whatever is being asked. */
export const confirmQueue = createConfirmQueue();

export function useConfirm(): (options: ConfirmOptions) => Promise<boolean> {
    return confirmQueue.ask;
}
