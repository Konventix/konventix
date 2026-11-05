<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { createDeduper } from '../lib/camera';
import { unlockAudio } from '../lib/feedback';
import { t } from '../lib/i18n';
import type { ScanHistoryEntry } from '../lib/store';
import { formatCountdown, undoCandidate } from '../lib/undo';
import { useCameraPicker } from '../lib/useCameraPicker';
import type { Verdict } from '../lib/verdict';
import { keepAwake, keepAwakeWhileVisible } from '../lib/wakelock';
import { shouldRefocusWedge } from '../lib/wedge';
import CameraSheet from './CameraSheet.vue';
import CameraView from './CameraView.vue';

/**
 * The door's main screen (entrance PWA design §6.3): camera viewport between a
 * status bar and the IN/OUT switch. It only emits; the parent decides what a
 * code means. A hidden wedge input takes USB/Bluetooth scanners, which type
 * the code and press Enter.
 */
const props = defineProps<{
    eventName: string;
    checkpointName: string;
    /** "Station: Einlass Nord (Check-in)": where the checkpoint stands on the plan, if it does. */
    stationLabel: string | null;
    syncState: 'synced' | 'signature_only' | 'offline';
    queued: number;
    rejectedUnseen: number;
    /** Everything listed as "rejected afterwards", seen or not: the chip stays reachable. */
    rejectedTotal: number;
    /** A sheet (the rejected list) covers the scanner: the camera rests meanwhile. */
    sheetOpen: boolean;
    direction: 'in' | 'out';
    verdict: Verdict | null;
    soundOn: boolean;
    overlayOpen: boolean;
    /** The device's scan history: the undo strip offers its newest check-in. */
    history: ScanHistoryEntry[];
    /**
     * The PIN lock is on (#657): the camera rests, the wedge input is ignored
     * and nothing behind the lock screen can be reached or focused.
     */
    locked?: boolean;
    /** The device has a PIN lock that works: the lock button is offered. */
    lockAvailable?: boolean;
    /** A PIN is configured but this page cannot check it (no secure context). */
    lockUnavailable?: boolean;
}>();

const emit = defineEmits<{
    code: [code: string];
    'update:direction': [direction: 'in' | 'out'];
    'open-rejected': [];
    'toggle-sound': [];
    'open-reset': [];
    lock: [];
    /** `settled(true)` once the undo is recorded; the strip confirms only then. */
    undo: [clientScanId: string, settled: (ok: boolean) => void];
}>();

const camera = ref<InstanceType<typeof CameraView> | null>(null);
const section = ref<HTMLElement | null>(null);
const wedge = ref<HTMLInputElement | null>(null);
const hasTorch = ref(false);
const torchOn = ref(false);
const picker = useCameraPicker({
    fallbackLabel: (position) =>
        t('Camera :number', { number: String(position) }),
});
const pickerOpen = ref(false);
const currentCamera = ref<string | null>(null);
// The choice of this session; survives storage that cannot persist it.
const chosenCamera = ref<string | null>(null);
const cameraError = ref<'denied' | 'unavailable' | null>(null);
// Bumped to remount the camera after the guest is asked to allow it again.
const cameraKey = ref(0);
let stopAwake: (() => void) | null = null;
// A scanner that double-triggers must not write two rows (the camera dedupes its own).
const wedgeDeduper = createDeduper();

function focusWedge(): void {
    wedge.value?.focus({ preventScroll: true });
}

function onCode(code: string): void {
    // A frame decoded just as the lock came down must not become a scan.
    if (!props.locked) {
        emit('code', code);
    }
}

function onWedgeBlur(event: FocusEvent): void {
    const target =
        event.relatedTarget instanceof HTMLElement ? event.relatedTarget : null;
    const inside =
        target !== null && (section.value?.contains(target) ?? false);

    if (
        shouldRefocusWedge(
            target,
            inside,
            props.overlayOpen || pickerOpen.value,
        )
    ) {
        // After the blur has settled, or the browser hands focus straight back.
        window.setTimeout(focusWedge, 0);
    }
}

/** A tapped button keeps focus otherwise, and the scanner's Enter would click it. */
function refocusAfterTap(): void {
    void nextTick(() => {
        if (!props.overlayOpen && !pickerOpen.value) {
            focusWedge();
        }
    });
}

function submitWedge(): void {
    const value = (wedge.value?.value ?? '').trim();

    if (wedge.value !== null) {
        wedge.value.value = '';
    }

    if (props.locked) {
        return;
    }

    if (value !== '' && wedgeDeduper.accept(value)) {
        emit('code', value);
    }
}

function choose(direction: 'in' | 'out'): void {
    unlockAudio();
    emit('update:direction', direction);
    refocusAfterTap();
}

async function toggleTorch(): Promise<void> {
    const next = !torchOn.value;

    try {
        await camera.value?.setTorch(next);
        torchOn.value = next;
    } catch {
        // The torch refused; the button keeps showing the real state.
    }

    refocusAfterTap();
}

function onCameraReady(torch: boolean, deviceId: string | null): void {
    cameraError.value = null;
    // A switched camera starts with its own torch, off.
    hasTorch.value = torch;
    torchOn.value = false;
    currentCamera.value = deviceId;

    // The chosen camera failed and the scanner fell back: roll the choice back.
    if (deviceId !== null && chosenCamera.value !== null) {
        chosenCamera.value = deviceId;
    }

    // Labels only exist once the camera permission is granted.
    void picker.refresh();
}

function closePicker(): void {
    pickerOpen.value = false;
    refocusAfterTap();
}

function chooseCamera(deviceId: string): void {
    picker.choose(deviceId);
    chosenCamera.value = deviceId;
    pickerOpen.value = false;
    refocusAfterTap();
}

function onCameraError(kind: 'denied' | 'unavailable'): void {
    cameraError.value = kind;
    hasTorch.value = false;
}

function retryCamera(): void {
    cameraError.value = null;
    cameraKey.value += 1;
}

// The undo strip (spec §6.4): ticks once a second so the countdown and the
// five-minute cut-off follow the device clock.
const now = ref(new Date());
let timer: number | undefined;
let undoneTimer: number | undefined;
const undone = ref<string | null>(null);

const candidate = computed(() => undoCandidate(props.history, now.value));

const countdown = computed(() =>
    formatCountdown(candidate.value?.remaining_ms ?? 0),
);

// A scan newer than the last tick must not read as older than it is.
watch(
    () => props.history,
    () => {
        now.value = new Date();
    },
);

let undoing = false;

function undo(): void {
    const current = candidate.value;

    if (current === null || undoing) {
        return;
    }

    undoing = true;
    emit('undo', current.client_scan_id, (ok) => {
        undoing = false;

        if (ok) {
            undone.value = current.ticket_reference;
            window.clearTimeout(undoneTimer);
            undoneTimer = window.setTimeout(() => (undone.value = null), 3000);
        }
    });
    // The scanner's Enter would otherwise click a button that kept focus.
    refocusAfterTap();
}

onMounted(() => {
    picker.start();
    stopAwake = keepAwakeWhileVisible(keepAwake());
    focusWedge();
    timer = window.setInterval(() => {
        now.value = new Date();
    }, 1000);
});
onBeforeUnmount(() => {
    picker.stop();
    stopAwake?.();
    window.clearInterval(timer);
    window.clearTimeout(undoneTimer);
});

defineExpose({
    /** Lets the camera read again after a code that produced no verdict. */
    resume: (): void => camera.value?.resume(),
});

watch(
    () => props.verdict,
    (now, before) => {
        // Set -> null: the answer is gone, the door is open for the next code.
        // Green resumes at once (it closes on the next code, amending "the
        // camera pauses until the verdict closes"); yellow and red keep the
        // camera paused until they are answered or dismissed.
        if ((before !== null && now === null) || now?.kind === 'green') {
            camera.value?.resume();
        }
    },
);
watch(
    () => props.overlayOpen,
    (open) => {
        if (!open) {
            void nextTick(focusWedge);
        }
    },
);
</script>

<template>
    <section
        ref="section"
        class="scan"
        :inert="locked ? true : undefined"
        :aria-hidden="locked ? 'true' : undefined"
    >
        <header class="top">
            <div class="where">
                <strong class="event">{{ eventName }}</strong>
                <span class="checkpoint">{{ checkpointName }}</span>
                <span v-if="stationLabel" class="station" data-test="station">{{
                    stationLabel
                }}</span>
            </div>
            <span :class="['pill', syncState]">
                {{
                    syncState === 'synced'
                        ? $t('Synced')
                        : syncState === 'signature_only'
                          ? $t('Signature only')
                          : $t('Offline')
                }}
            </span>
            <span v-if="queued > 0" class="queued">{{
                $t(':count queued', { count: String(queued) })
            }}</span>
            <slot name="name-tag" />
            <!-- The only record of who to deal with in person: reachable for
                 as long as the list has entries, loud only while unseen. -->
            <button
                v-if="rejectedTotal > 0"
                type="button"
                :class="['chip', { rejected: rejectedUnseen > 0 }]"
                @click="emit('open-rejected')"
            >
                {{
                    $t(':count rejected afterwards', {
                        count: String(
                            rejectedUnseen > 0 ? rejectedUnseen : rejectedTotal,
                        ),
                    })
                }}
            </button>
            <button
                type="button"
                class="chip"
                :aria-pressed="soundOn"
                @click="
                    emit('toggle-sound');
                    refocusAfterTap();
                "
            >
                {{ $t('Sound') }}
            </button>
            <button
                v-if="picker.available.value"
                type="button"
                class="chip"
                data-test="camera-button"
                @click="pickerOpen = true"
            >
                {{ $t('Camera') }}
            </button>
            <span
                v-if="lockUnavailable"
                class="queued"
                data-test="lock-unavailable"
            >
                {{
                    $t('PIN lock unavailable: this page is not secure (HTTPS).')
                }}
            </span>
            <button
                v-if="lockAvailable"
                type="button"
                class="chip"
                data-test="lock-button"
                @click="emit('lock')"
            >
                {{ $t('Lock door') }}
            </button>
            <button
                type="button"
                class="chip"
                data-test="reset-button"
                @click="emit('open-reset')"
            >
                {{ $t('Reset device') }}
            </button>
        </header>

        <div class="viewport">
            <CameraView
                :key="cameraKey"
                ref="camera"
                :active="!sheetOpen && !pickerOpen && !locked"
                :camera-id="chosenCamera"
                @code="onCode"
                @ready="onCameraReady"
                @error="onCameraError"
            />
            <button
                v-if="hasTorch"
                type="button"
                class="chip torch"
                :aria-pressed="torchOn"
                @click="toggleTorch"
            >
                {{ $t('Torch') }}
            </button>
            <div v-if="cameraError !== null" class="banner" role="alert">
                <p>
                    {{
                        $t(
                            'The camera is not available. You can still scan with a hardware scanner.',
                        )
                    }}
                </p>
                <button
                    v-if="cameraError === 'denied'"
                    type="button"
                    class="chip"
                    @click="retryCamera"
                >
                    {{ $t('Allow camera access to scan') }}
                </button>
            </div>
        </div>

        <div
            v-if="undone !== null || candidate !== null"
            class="undo"
            role="status"
            data-test="undo-strip"
        >
            <span v-if="undone !== null" class="undo-text">
                {{ $t('Undone: :reference', { reference: undone }) }}
            </span>
            <template v-else-if="candidate !== null">
                <span class="undo-text">
                    {{
                        $t('Last: :reference checked in', {
                            reference: candidate.ticket_reference,
                        })
                    }}
                    <span class="countdown">{{ countdown }}</span>
                </span>
                <button
                    type="button"
                    class="undo-btn"
                    data-test="undo-button"
                    @click="undo"
                >
                    {{ $t('Undo') }}
                </button>
            </template>
        </div>

        <footer class="bottom">
            <div class="direction" role="group" :aria-label="$t('Direction')">
                <button
                    type="button"
                    class="dir"
                    :aria-pressed="direction === 'in'"
                    @click="choose('in')"
                >
                    {{ $t('In') }}
                </button>
                <button
                    type="button"
                    class="dir"
                    :aria-pressed="direction === 'out'"
                    @click="choose('out')"
                >
                    {{ $t('Out') }}
                </button>
            </div>
            <slot name="search" />
        </footer>

        <CameraSheet
            v-if="pickerOpen"
            :cameras="picker.cameras.value"
            :current="currentCamera"
            @choose="chooseCamera"
            @close="closePicker"
        />

        <input
            ref="wedge"
            class="wedge"
            inputmode="none"
            autocomplete="off"
            :aria-label="$t('Scanner input')"
            @keyup.enter="submitWedge"
            @blur="onWedgeBlur"
        />
    </section>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008). */
.scan {
    display: flex;
    flex-direction: column;
    height: 100dvh;
    background: var(--surface);
    color: var(--text);
}
.top,
.bottom {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem 0.75rem;
    padding: 0.5rem 0.75rem;
}
.where {
    display: grid;
    margin-right: auto;
}
.checkpoint,
.station,
.queued {
    color: var(--text-muted);
}
.pill {
    padding: 0.2rem 0.6rem;
    border: 2px solid currentColor;
    border-radius: 999px;
    font-weight: 700;
}
.pill.synced {
    color: var(--success);
}
.pill.signature_only {
    color: var(--warning);
}
.pill.offline {
    color: var(--danger);
}
.chip {
    min-height: 2.75rem;
    padding: 0.4rem 0.9rem;
    border: 2px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    font-weight: 600;
    cursor: pointer;
}
.chip[aria-pressed='true'] {
    border-color: var(--accent);
    box-shadow: inset 0 0 0 2px var(--accent);
}
.rejected {
    background: var(--danger);
    border-color: var(--danger);
    color: var(--danger-contrast);
}
.viewport {
    position: relative;
    flex: 1;
    min-height: 0;
    overflow: hidden;
}
.torch {
    position: absolute;
    right: 0.75rem;
    bottom: 0.75rem;
}
.banner {
    position: absolute;
    inset: 0;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: 1rem;
    padding: 1.5rem;
    text-align: center;
    background: var(--surface-inverted);
    color: var(--surface);
}
.banner p {
    margin: 0;
    max-width: 30rem;
    font-size: 1.2rem;
}
.undo {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.5rem 0.75rem;
    border-top: 2px solid var(--border);
    background: var(--surface-muted);
    color: var(--text);
    font-size: 1.1rem;
}
.undo-text {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-weight: 600;
}
.countdown {
    margin-left: 0.5rem;
    color: var(--text-muted);
    font-variant-numeric: tabular-nums;
}
.undo-btn {
    flex-shrink: 0;
    min-height: 48px;
    padding: 0 1.25rem;
    border: 2px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}
.direction {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0.75rem;
    flex: 1;
}
.dir {
    min-height: 64px;
    border: 3px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    font-size: 1.5rem;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    cursor: pointer;
}
.dir[aria-pressed='true'] {
    background: var(--accent);
    border-color: var(--accent);
    color: var(--on-accent);
}
button:focus-visible {
    outline: 4px solid var(--text);
    outline-offset: 2px;
}
/* Off-screen, not display:none: a hidden input cannot hold focus. */
.wedge {
    position: absolute;
    left: -9999px;
    width: 1px;
    height: 1px;
    opacity: 0;
}
</style>
