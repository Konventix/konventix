/**
 * The slider's autoplay state machine, kept out of the component so it can be
 * tested with fake timers (vitest runs without a DOM or Vue test utils,
 * .ai/rules/js.md). It runs only once `mount()` was called (so server
 * rendering never starts a timer), never under reduced motion, and pauses
 * while the pointer is over the slider, while keyboard focus is inside it and
 * after the visitor pressed the pause button.
 */
export type Autoplay = {
    mount(): void;
    unmount(): void;
    configure(options: { enabled: boolean; intervalSeconds: number }): void;
    setReducedMotion(value: boolean): void;
    setHovered(value: boolean): void;
    setFocused(value: boolean): void;
    setPaused(value: boolean): void;
    readonly running: boolean;
};

export function createAutoplay(
    tick: () => void,
    onRunningChange: (running: boolean) => void = () => {},
): Autoplay {
    const state = {
        mounted: false,
        enabled: false,
        intervalSeconds: 6,
        reduced: false,
        hovered: false,
        focused: false,
        paused: false,
    };
    let timer: ReturnType<typeof setInterval> | null = null;
    let was = false;

    function isRunning(): boolean {
        return (
            state.mounted &&
            state.enabled &&
            !state.reduced &&
            !state.hovered &&
            !state.focused &&
            !state.paused
        );
    }

    function sync(restart = false): void {
        const now = isRunning();

        if (timer !== null && (!now || restart)) {
            clearInterval(timer);
            timer = null;
        }

        if (now && timer === null) {
            timer = setInterval(tick, state.intervalSeconds * 1000);
        }

        if (now !== was) {
            was = now;
            onRunningChange(now);
        }
    }

    return {
        mount() {
            state.mounted = true;
            sync();
        },
        unmount() {
            state.mounted = false;
            sync();
        },
        configure(options) {
            const changed = options.intervalSeconds !== state.intervalSeconds;

            state.enabled = options.enabled;
            state.intervalSeconds = options.intervalSeconds;
            sync(changed);
        },
        setReducedMotion(value) {
            state.reduced = value;
            sync();
        },
        setHovered(value) {
            state.hovered = value;
            sync();
        },
        setFocused(value) {
            state.focused = value;
            sync();
        },
        setPaused(value) {
            state.paused = value;
            sync();
        },
        get running() {
            return isRunning();
        },
    };
}
