<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { cameraFailure, startScanner } from '../lib/camera';
import type { Scanner } from '../lib/camera';

/**
 * The one place the door's camera lives (scan and pairing screens share it).
 * Runs while `active` and the page is visible; a hidden tab releases the
 * camera and coming back restarts it. A code pauses the scanner until the
 * parent calls `resume()`.
 */
const props = defineProps<{ active: boolean }>();
const emit = defineEmits<{
    code: [code: string];
    error: [kind: 'denied' | 'unavailable'];
    ready: [hasTorch: boolean, deviceId: string | null];
}>();

const video = ref<HTMLVideoElement | null>(null);
let scanner: Scanner | null = null;
let starting = false;
let unmounted = false;

function shouldRun(): boolean {
    return !unmounted && props.active && document.visibilityState !== 'hidden';
}

async function start(deviceId: string | null = null): Promise<void> {
    if (scanner !== null || starting || video.value === null || !shouldRun()) {
        return;
    }

    starting = true;

    try {
        const started = await startScanner(
            video.value,
            (code) => {
                try {
                    emit('code', code);
                } catch (error) {
                    // A throwing listener must not leave the door deaf: the scanner
                    // paused itself before calling us, so let go of it again.
                    started.resume();
                    console.error(error);
                }
            },
            { deviceId },
        );

        if (!shouldRun()) {
            started.stop();

            return;
        }

        scanner = started;
        emit('ready', started.hasTorch, started.deviceId);
    } catch (error) {
        if (shouldRun()) {
            emit('error', cameraFailure(error));
        }
    } finally {
        starting = false;
    }
}

function stop(): void {
    scanner?.stop();
    scanner = null;
}

function onVisibility(): void {
    if (document.visibilityState === 'hidden') {
        stop();
    } else {
        void start();
    }
}

watch(
    () => props.active,
    (active) => {
        if (active) {
            void start();
        } else {
            stop();
        }
    },
);

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility);
    void start();
});

onBeforeUnmount(() => {
    unmounted = true;
    document.removeEventListener('visibilitychange', onVisibility);
    stop();
});

/** Switch cameras: let go of the current one, start on `deviceId`. */
async function switchTo(deviceId: string): Promise<void> {
    // A start still in flight finishes first (it holds `starting`) and would
    // leave its own scanner behind, so let go once it has settled.
    while (starting) {
        await new Promise((resolve) => setTimeout(resolve, 20));
    }

    stop();
    await start(deviceId);
}

defineExpose({
    switchTo,
    resume: (): void => scanner?.resume(),
    setTorch: async (on: boolean): Promise<void> => scanner?.setTorch(on),
});
</script>

<template>
    <video ref="video" class="camera" playsinline muted autoplay />
</template>

<style scoped>
.camera {
    width: 100%;
    height: 100%;
    object-fit: cover;
    background: var(--surface-inverted);
}
</style>
