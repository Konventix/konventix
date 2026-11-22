import { onBeforeUnmount, onMounted } from 'vue';
import type { Ref } from 'vue';

/**
 * The holographic sheen of a ticket (#824), purely decorative: it moves three
 * CSS custom properties on `target` and draws nothing itself.
 *
 *  - `--holo-x`, `--holo-y`: where the light sits, in percent of the box.
 *  - `--holo-a`: how strong the glare is (the stylesheet's default until the
 *    sweep starts, 1 while it runs).
 *
 * The light sweeps over the card on its own, continuously, like a holo
 * sticker turned under a lamp. It starts the first time somebody shows
 * interest: a mouse or pen hovering the card, a tap on it, or the phone
 * actually moving (`deviceorientation` more than `MOVED` degrees away from
 * its first reading). From then on it keeps sweeping, also after the pointer
 * has left; the pointer or the tilt only pulls the light a little towards
 * itself (`STEER`), so the card still answers the angle it is looked at
 * from. It pauses while the card is off screen and stops on unmount.
 *
 * iOS only delivers the tilt after `DeviceOrientationEvent.requestPermission()`,
 * which must be asked from a user gesture, so it is asked on the first tap on
 * the box (`click`) and nothing is shown or said if it is refused or missing;
 * the tap starts the sweep either way. Other browsers need no permission and
 * listen from the start.
 *
 * With `prefers-reduced-motion: reduce` nothing is listened to at all: the
 * stylesheet's own defaults paint a still, subtle gradient. Call it from a
 * component's setup; the server render touches nothing.
 */
/** Degrees of tilt that carry the light from one edge to the other. */
const TILT_RANGE = 30;
/** How a phone is usually held: leaning back a little from upright. */
const NEUTRAL_BETA = 45;
/** Degrees the phone has to move from its first reading to start the sweep. */
const MOVED = 3;
/** How strongly the pointer or the tilt pulls the sweeping light towards itself. */
export const STEER = 0.4;

type PermissionedOrientation = typeof DeviceOrientationEvent & {
    requestPermission?: () => Promise<'granted' | 'denied'>;
};

type Point = { x: number; y: number };

function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
}

/** Where the sweeping light is after `seconds`: a slow figure over the whole card. */
export function sweepAt(seconds: number): Point {
    return {
        x: 50 + 46 * Math.sin(seconds * 0.9),
        y: 45 + 40 * Math.sin(seconds * 1.3 + 0.8),
    };
}

export function useHoloTilt(target: Ref<HTMLElement | null>): void {
    let listening = false;
    let orientationOn = false;
    let askedPermission = false;
    let sweeping = false;
    let visible = true;
    let frame: number | null = null;
    let startedAt: number | null = null;
    let steer: Point | null = null;
    let firstTilt: { gamma: number; beta: number } | null = null;
    let observer: IntersectionObserver | null = null;

    function place(x: number, y: number, strength: number): void {
        const element = target.value;

        if (element === null) {
            return;
        }

        element.style.setProperty('--holo-x', `${x.toFixed(1)}%`);
        element.style.setProperty('--holo-y', `${y.toFixed(1)}%`);
        element.style.setProperty('--holo-a', strength.toFixed(2));
    }

    function tick(now: number): void {
        frame = null;

        if (!sweeping || !visible) {
            return;
        }

        startedAt ??= now;
        const light = sweepAt((now - startedAt) / 1000);

        place(
            steer === null ? light.x : light.x * (1 - STEER) + steer.x * STEER,
            steer === null ? light.y : light.y * (1 - STEER) + steer.y * STEER,
            1,
        );
        frame = window.requestAnimationFrame(tick);
    }

    function startSweep(): void {
        if (sweeping) {
            return;
        }

        sweeping = true;
        frame = window.requestAnimationFrame(tick);
    }

    function onPointerMove(event: PointerEvent): void {
        const element = target.value;

        if (element === null) {
            return;
        }

        const box = element.getBoundingClientRect();

        if (box.width === 0 || box.height === 0) {
            return;
        }

        steer = {
            x: clamp(((event.clientX - box.left) / box.width) * 100, 0, 100),
            y: clamp(((event.clientY - box.top) / box.height) * 100, 0, 100),
        };
        startSweep();
    }

    function onPointerLeave(): void {
        steer = null;
    }

    function onOrientation(event: DeviceOrientationEvent): void {
        if (event.gamma === null || event.beta === null) {
            return;
        }

        firstTilt ??= { gamma: event.gamma, beta: event.beta };

        if (
            Math.abs(event.gamma - firstTilt.gamma) > MOVED ||
            Math.abs(event.beta - firstTilt.beta) > MOVED
        ) {
            startSweep();
        }

        steer = {
            x:
                50 +
                (clamp(event.gamma, -TILT_RANGE, TILT_RANGE) / TILT_RANGE) * 50,
            y:
                50 +
                (clamp(event.beta - NEUTRAL_BETA, -TILT_RANGE, TILT_RANGE) /
                    TILT_RANGE) *
                    50,
        };
    }

    function startOrientation(): void {
        if (!orientationOn) {
            orientationOn = true;
            window.addEventListener('deviceorientation', onOrientation);
        }
    }

    function onClick(): void {
        startSweep();

        const ask = (window.DeviceOrientationEvent as PermissionedOrientation)
            .requestPermission;

        if (askedPermission || typeof ask !== 'function') {
            return;
        }

        askedPermission = true;

        // A refusal, or a browser that throws, is not worth a word: the light
        // just keeps sweeping and following the pointer.
        ask.call(window.DeviceOrientationEvent)
            .then((answer) => {
                if (answer === 'granted') {
                    startOrientation();
                }
            })
            .catch(() => undefined);
    }

    onMounted(() => {
        const element = target.value;

        if (
            element === null ||
            typeof window === 'undefined' ||
            (typeof window.matchMedia === 'function' &&
                window.matchMedia('(prefers-reduced-motion: reduce)').matches)
        ) {
            return;
        }

        listening = true;
        element.addEventListener('pointermove', onPointerMove);
        element.addEventListener('pointerleave', onPointerLeave);
        element.addEventListener('click', onClick);

        if (typeof window.IntersectionObserver === 'function') {
            observer = new window.IntersectionObserver((entries) => {
                visible = entries.some((entry) => entry.isIntersecting);

                if (visible && sweeping && frame === null) {
                    frame = window.requestAnimationFrame(tick);
                }
            });
            observer.observe(element);
        }

        if (
            typeof window.DeviceOrientationEvent !== 'undefined' &&
            typeof (window.DeviceOrientationEvent as PermissionedOrientation)
                .requestPermission !== 'function'
        ) {
            startOrientation();
        }
    });

    onBeforeUnmount(() => {
        if (!listening) {
            return;
        }

        sweeping = false;

        if (frame !== null) {
            window.cancelAnimationFrame(frame);
            frame = null;
        }

        observer?.disconnect();

        const element = target.value;

        element?.removeEventListener('pointermove', onPointerMove);
        element?.removeEventListener('pointerleave', onPointerLeave);
        element?.removeEventListener('click', onClick);
        window.removeEventListener('deviceorientation', onOrientation);
    });
}
