import { computed, ref } from 'vue';
import { listCameras, rememberCamera } from './camera';
import type { CameraOption, CameraStorage } from './camera';

type PickerDevices = Pick<MediaDevices, 'enumerateDevices'> &
    Partial<Pick<MediaDevices, 'addEventListener' | 'removeEventListener'>>;

/**
 * The door's camera list for the scan screen's "Camera" control: the video
 * inputs the browser knows, refreshed on `devicechange` (a webcam plugged in
 * or pulled out). The control only shows with more than one. Devices and
 * storage are injected like camera.ts does, so the logic runs without a
 * browser; the choice is stored in localStorage (see CAMERA_STORAGE_KEY).
 */
export function useCameraPicker(
    deps: {
        mediaDevices?: PickerDevices | undefined;
        storage?: CameraStorage | undefined;
        fallbackLabel?: (position: number) => string;
    } = {},
) {
    const mediaDevices =
        'mediaDevices' in deps
            ? deps.mediaDevices
            : (globalThis.navigator?.mediaDevices as PickerDevices | undefined);

    const cameras = ref<CameraOption[]>([]);
    const available = computed(() => cameras.value.length > 1);
    let unmounted = false;

    async function refresh(): Promise<void> {
        const found = await listCameras(mediaDevices, deps.fallbackLabel);

        if (!unmounted) {
            cameras.value = found;
        }
    }

    /** Remembers the camera; the caller restarts the scanner on it. */
    function choose(deviceId: string): void {
        rememberCamera(deviceId, deps.storage);
    }

    /** Call once from `onMounted`. */
    function start(): void {
        mediaDevices?.addEventListener?.('devicechange', refresh);
        void refresh();
    }

    /** Call from `onBeforeUnmount`. */
    function stop(): void {
        unmounted = true;
        mediaDevices?.removeEventListener?.('devicechange', refresh);
    }

    return { cameras, available, refresh, choose, start, stop };
}
