import { onBeforeUnmount, onMounted, watch } from 'vue';
import type { Ref } from 'vue';

/**
 * Run `tick` every `intervalMs` while `enabled` holds and the tab is
 * visible (console dashboards, #503: live zones refresh every 60 s while an
 * event runs, and pause in background tabs).
 *
 * A hidden tab stops the interval; becoming visible again runs `tick` once
 * at once — what the reader sees is stale — and resumes. Nothing starts
 * during setup, so the server render never touches `document` or a timer;
 * the listener and the interval are gone on unmount. Call it from a
 * component's setup.
 */
export function usePollWhileVisible(
    intervalMs: number,
    tick: () => void,
    enabled: Readonly<Ref<boolean>>,
): void {
    let timer: ReturnType<typeof setInterval> | null = null;
    let mounted = false;

    function stop(): void {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    }

    function sync(catchUp: boolean): void {
        if (!mounted) {
            return;
        }

        if (!enabled.value || document.visibilityState !== 'visible') {
            stop();

            return;
        }

        if (timer === null) {
            if (catchUp) {
                tick();
            }

            timer = setInterval(tick, intervalMs);
        }
    }

    function onVisibilityChange(): void {
        sync(true);
    }

    onMounted(() => {
        mounted = true;
        document.addEventListener('visibilitychange', onVisibilityChange);
        sync(false);
    });

    watch(enabled, () => sync(false));

    onBeforeUnmount(() => {
        mounted = false;
        stop();
        document.removeEventListener('visibilitychange', onVisibilityChange);
    });
}
