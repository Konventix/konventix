import { onBeforeUnmount, onMounted } from 'vue';
import type { Ref } from 'vue';

/**
 * The holographic sheen of a ticket (#824), purely decorative: it moves three
 * CSS custom properties on `target` and draws nothing itself.
 *
 *  - `--holo-x`, `--holo-y`: where the light sits, in percent of the box.
 *  - `--holo-a`: how strong the glare is, 0 at rest, 1 under the pointer.
 *
 * A mouse or pen moves the light with the pointer. A phone moves it with the
 * tilt of the device (`deviceorientation`); iOS only delivers that after
 * `DeviceOrientationEvent.requestPermission()`, which must be asked from a
 * user gesture, so it is asked on the first tap on the box (`click`) and
 * nothing is shown or said if it is refused or missing. Other browsers need no
 * permission and listen from the start.
 *
 * With `prefers-reduced-motion: reduce` nothing is listened to at all: the
 * stylesheet's own defaults paint a still, subtle gradient. Call it from a
 * component's setup; the server render touches nothing.
 */
const REST_X = 50;
const REST_Y = 35;
/** Degrees of tilt that carry the light from one edge to the other. */
const TILT_RANGE = 30;
/** How a phone is usually held: leaning back a little from upright. */
const NEUTRAL_BETA = 45;

type PermissionedOrientation = typeof DeviceOrientationEvent & {
    requestPermission?: () => Promise<'granted' | 'denied'>;
};

function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
}

export function useHoloTilt(target: Ref<HTMLElement | null>): void {
    let listening = false;
    let orientationOn = false;
    let askedPermission = false;

    function place(x: number, y: number, strength: number): void {
        const element = target.value;

        if (element === null) {
            return;
        }

        element.style.setProperty('--holo-x', `${x.toFixed(1)}%`);
        element.style.setProperty('--holo-y', `${y.toFixed(1)}%`);
        element.style.setProperty('--holo-a', strength.toFixed(2));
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

        place(
            clamp(((event.clientX - box.left) / box.width) * 100, 0, 100),
            clamp(((event.clientY - box.top) / box.height) * 100, 0, 100),
            1,
        );
    }

    function onPointerLeave(): void {
        place(REST_X, REST_Y, 0);
    }

    function onOrientation(event: DeviceOrientationEvent): void {
        if (event.gamma === null || event.beta === null) {
            return;
        }

        place(
            REST_X +
                (clamp(event.gamma, -TILT_RANGE, TILT_RANGE) / TILT_RANGE) * 50,
            REST_Y +
                (clamp(event.beta - NEUTRAL_BETA, -TILT_RANGE, TILT_RANGE) /
                    TILT_RANGE) *
                    50,
            1,
        );
    }

    function startOrientation(): void {
        if (!orientationOn) {
            orientationOn = true;
            window.addEventListener('deviceorientation', onOrientation);
        }
    }

    function onClick(): void {
        const ask = (window.DeviceOrientationEvent as PermissionedOrientation)
            .requestPermission;

        if (askedPermission || typeof ask !== 'function') {
            return;
        }

        askedPermission = true;

        // A refusal, or a browser that throws, is not worth a word: the sheen
        // just keeps following the pointer.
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

        if (typeof window.DeviceOrientationEvent === 'undefined') {
            return;
        }

        if (
            typeof (window.DeviceOrientationEvent as PermissionedOrientation)
                .requestPermission === 'function'
        ) {
            element.addEventListener('click', onClick);
        } else {
            startOrientation();
        }
    });

    onBeforeUnmount(() => {
        if (!listening) {
            return;
        }

        const element = target.value;

        element?.removeEventListener('pointermove', onPointerMove);
        element?.removeEventListener('pointerleave', onPointerLeave);
        element?.removeEventListener('click', onClick);
        window.removeEventListener('deviceorientation', onOrientation);
    });
}
