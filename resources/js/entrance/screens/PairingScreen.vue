<script setup lang="ts">
import { ref } from 'vue';
import { pairingTokenFromScan, parsePastedPairing } from '../lib/pairing';
import CameraView from './CameraView.vue';

/**
 * The screen a device shows without a token, or between receiving one and
 * hearing back from the server (entrance PWA design §6.1, D-ENT-01). There is
 * no login and no event id to type: the console creates the device and shows
 * its token as a QR; the tablet reads it from the `#pair=` fragment the QR's
 * URL carries — scanning the QR with the tablet's camera app is enough — or
 * takes it from the paste field, or reads the QR with the app's own camera
 * (the shared `CameraView`; the result leaves through the same `pair` event).
 *
 * It renders three states from its props and owns none of the pairing logic:
 * `revoked` (the last token was rejected — revoked, expired or never valid),
 * `connecting` (a token is stored, the first sync has not answered) and
 * `unreachable` (that sync failed on the network).
 */
const props = defineProps<{
    connecting: boolean;
    unreachable: boolean;
    revoked: boolean;
    /** The address carried a `#pair=` that is not a valid code. */
    invalidLink?: boolean;
    /** Storing the token on this device failed (private mode, no space). */
    pairFailed?: boolean;
}>();

const emit = defineEmits<{
    pair: [token: string];
    retry: [];
}>();

const pasted = ref('');
const invalid = ref(props.invalidLink === true);

const cameraOpen = ref(false);
const cameraError = ref(false);
const notPairingCode = ref(false);
const camera = ref<InstanceType<typeof CameraView> | null>(null);

function openCamera(): void {
    cameraError.value = false;
    notPairingCode.value = false;
    cameraOpen.value = true;
}

function closeCamera(): void {
    cameraOpen.value = false;
    notPairingCode.value = false;
}

function onCameraCode(code: string): void {
    const token = pairingTokenFromScan(code);

    if (token === null) {
        // Not ours (a ticket, say): say so and let the operator try again.
        notPairingCode.value = true;
        camera.value?.resume();

        return;
    }

    cameraOpen.value = false;
    notPairingCode.value = false;
    emit('pair', token);
}

function submit(): void {
    const token = parsePastedPairing(pasted.value);

    if (token === null) {
        invalid.value = true;

        return;
    }

    invalid.value = false;
    pasted.value = '';
    emit('pair', token);
}
</script>

<template>
    <section class="panel" aria-labelledby="pairing-title">
        <h1 id="pairing-title">{{ $t('Pair this device') }}</h1>

        <p v-if="revoked" class="notice notice-danger" role="alert">
            {{
                $t(
                    'This device was revoked, or its code is not valid. Ask an administrator for a new pairing code.',
                )
            }}
        </p>

        <p v-if="pairFailed" class="notice notice-danger" role="alert">
            {{
                $t(
                    'This device could not save the pairing. Check its storage and try again.',
                )
            }}
        </p>

        <template v-if="connecting || unreachable">
            <p v-if="unreachable" class="notice" role="status">
                {{
                    $t(
                        'The server could not be reached. Check the connection and try again.',
                    )
                }}
            </p>
            <p v-else class="notice" role="status">
                {{ $t('Connecting to the server…') }}
            </p>
            <button v-if="unreachable" class="btn" @click="emit('retry')">
                {{ $t('Try again') }}
            </button>
        </template>

        <template v-else>
            <p>
                {{
                    $t(
                        'Scan the pairing code from the console with this device’s camera app, or paste the code or its link below.',
                    )
                }}
            </p>
            <button
                v-if="!cameraOpen"
                type="button"
                class="btn"
                @click="openCamera"
            >
                {{ $t('Scan pairing code') }}
            </button>
            <div v-else class="camera-box">
                <div class="viewport">
                    <CameraView
                        ref="camera"
                        :active="cameraOpen"
                        @code="onCameraCode"
                        @error="cameraError = true"
                    />
                </div>
                <p v-if="cameraError" class="error" role="alert">
                    {{
                        $t(
                            'The camera is not available. Paste the pairing code below instead.',
                        )
                    }}
                </p>
                <p v-if="notPairingCode" class="error" role="alert">
                    {{ $t('This is not a pairing code.') }}
                </p>
                <button
                    type="button"
                    class="btn btn-quiet"
                    @click="closeCamera"
                >
                    {{ $t('Cancel') }}
                </button>
            </div>
            <label class="label" for="pairing-code">{{
                $t('Pairing code')
            }}</label>
            <input
                id="pairing-code"
                v-model="pasted"
                class="field"
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="invalid ? 'pairing-code-error' : undefined"
                @keyup.enter="submit"
            />
            <p
                v-if="invalid"
                id="pairing-code-error"
                class="error"
                role="alert"
            >
                {{ $t('That is not a pairing code.') }}
            </p>
            <button class="btn" @click="submit">{{ $t('Pair') }}</button>
        </template>
    </section>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008, .ai/rules/resources.md); the token
   definitions come from the entrance bundle's own CSS import, so this works
   with no uplink. The shared rules are repeated from EntranceApp.vue because
   scoped styles do not cross the component boundary. */
.panel {
    padding: 1.25rem;
    max-width: 32rem;
    margin: 0 auto;
}
.label {
    display: block;
    margin-top: 1rem;
    font-size: 0.85rem;
    color: var(--text-muted);
}
.field {
    display: block;
    width: 100%;
    margin: 0.35rem 0 0.5rem;
    padding: 0.75rem;
    font-size: 1rem;
    border-radius: var(--radius);
    border: 1px solid var(--border);
    background: var(--surface-raised);
    color: inherit;
}
.btn {
    width: 100%;
    padding: 0.85rem;
    font-size: 1rem;
    font-weight: 600;
    border: 0;
    border-radius: var(--radius);
    background: var(--accent);
    color: var(--on-accent);
}
.camera-box {
    display: grid;
    gap: 0.5rem;
}
.viewport {
    aspect-ratio: 1;
    width: 100%;
    overflow: hidden;
    border-radius: var(--radius);
}
.btn-quiet {
    background: var(--surface-muted);
    color: var(--text);
}
.notice {
    padding: 0.75rem 1rem;
    border-radius: var(--radius);
    background: var(--surface-muted);
    color: var(--text);
}
.notice-danger {
    background: var(--danger-surface);
    color: var(--danger);
}
.error {
    color: var(--danger);
    font-size: 0.9rem;
}
</style>
