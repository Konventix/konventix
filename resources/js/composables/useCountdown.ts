import type { ComputedRef, MaybeRefOrGetter, Ref } from 'vue';
import { computed, onBeforeUnmount, onMounted, ref, toValue, watch } from 'vue';

/** Two minutes before expiry (WCAG 2.2.1, ADR-0055 point 4). */
export const WARNING_SECONDS = 120;

/** `m:ss` for a remaining time in whole seconds; never negative. */
export function formatCountdown(totalSeconds: number): string {
    const safe = Math.max(0, Math.floor(totalSeconds));
    const minutes = Math.floor(safe / 60);
    const seconds = safe % 60;

    return `${minutes}:${seconds.toString().padStart(2, '0')}`;
}

export type Countdown = {
    /** Whole seconds left; null until the page is mounted (or without a deadline). */
    remainingSeconds: Ref<number | null>;
    /** `m:ss`; the deterministic placeholder until the first client tick. */
    display: ComputedRef<string>;
    /** True from the warning threshold until expiry. */
    warning: ComputedRef<boolean>;
    /** True once the deadline has passed (client-side only). */
    expired: ComputedRef<boolean>;
};

/**
 * A visible countdown to an instant, with a one-time warning flag and an
 * expiry flag (#182, WCAG 2.2.1). It reads no clock while rendering: the
 * server (SSR) and the first client render both show the placeholder, and
 * ticking starts in `onMounted`, so there is no hydration mismatch. The
 * display ticks once a second; the *announcement* must not — callers render
 * one `role="status"` that appears when `warning` turns true (its text does
 * not change per tick), and `onWarning` runs exactly once per crossing.
 */
export function useCountdown(
    expiresAt: MaybeRefOrGetter<string | null | undefined>,
    options: { warnAtSeconds?: number; onWarning?: () => void } = {},
): Countdown {
    const warnAt = options.warnAtSeconds ?? WARNING_SECONDS;
    const remainingSeconds = ref<number | null>(null);
    let timer: ReturnType<typeof setInterval> | null = null;
    let mounted = false;

    function tick(): void {
        const target = toValue(expiresAt);

        if (target === null || target === undefined) {
            remainingSeconds.value = null;
            stop();

            return;
        }

        remainingSeconds.value = Math.max(
            0,
            Math.ceil((new Date(target).getTime() - Date.now()) / 1000),
        );
    }

    function stop(): void {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    }

    function start(): void {
        tick();

        if (
            timer === null &&
            remainingSeconds.value !== null &&
            remainingSeconds.value !== 0
        ) {
            timer = setInterval(() => {
                tick();

                if (remainingSeconds.value === 0) {
                    stop();
                }
            }, 1000);
        }
    }

    onMounted(() => {
        mounted = true;
        start();
    });
    onBeforeUnmount(stop);

    // A pushed-forward deadline (every cart write extends the hold) re-arms
    // the clock and the warning.
    watch(
        () => toValue(expiresAt),
        () => {
            if (mounted) {
                start();
            }
        },
    );

    const warning = computed(
        () =>
            remainingSeconds.value !== null &&
            remainingSeconds.value > 0 &&
            remainingSeconds.value <= warnAt,
    );

    watch(warning, (now, before) => {
        if (now && !before) {
            options.onWarning?.();
        }
    });

    return {
        remainingSeconds,
        display: computed(() =>
            remainingSeconds.value === null
                ? '--:--'
                : formatCountdown(remainingSeconds.value),
        ),
        warning,
        expired: computed(() => remainingSeconds.value === 0),
    };
}
