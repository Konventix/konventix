<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { cameraFailure, startScanner } from '../lib/camera';
import type { Scanner } from '../lib/camera';
import { createChain } from '../lib/chain';

/**
 * The one place the door's camera lives (scan and pairing screens share it).
 * Runs while `active` and the page is visible; a hidden tab releases the
 * camera and coming back restarts it. A code pauses the scanner until the
 * parent calls `resume()`.
 */
const props = defineProps<{
    active: boolean;
    /** The camera the operator chose this session (kept even if storage fails). */
    cameraId?: string | null;
}>();
const emit = defineEmits<{
    code: [code: string];
    error: [kind: 'denied' | 'unavailable'];
    ready: [hasTorch: boolean, deviceId: string | null];
}>();

const video = ref<HTMLVideoElement | null>(null);
let scanner: Scanner | null = null;
// Starts and restarts queue here: there is never a second stream.
const queue = createChain();
let unmounted = false;

function shouldRun(): boolean {
    return !unmounted && props.active && document.visibilityState !== 'hidden';
}

function start(): Promise<void> {
    return queue(run);
}

async function run(): Promise<void> {
    if (scanner !== null || video.value === null || !shouldRun()) {
        return;
    }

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
            { deviceId: props.cameraId ?? null },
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

// A new choice restarts a running camera on it (once the queue is quiet);
// a resting camera simply uses it when it next starts.
watch(
    () => props.cameraId,
    (id) => {
        void queue(async () => {
            if (
                scanner === null ||
                id === undefined ||
                id === scanner.deviceId
            ) {
                return;
            }

            stop();
            await run();
        });
    },
);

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

defineExpose({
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
