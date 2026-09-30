<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { unlockAudio } from './lib/feedback';
import { useDoorSession } from './lib/useDoorSession';
import { useScanPipeline } from './lib/useScanPipeline';
import PairingScreen from './screens/PairingScreen.vue';
import RejectedList from './screens/RejectedList.vue';
import ScanScreen from './screens/ScanScreen.vue';
import VerdictOverlay from './screens/VerdictOverlay.vue';

/**
 * The door client's wiring (ADR-0033): the session (`lib/useDoorSession`)
 * owns the token, the cached feed, the sync timers and the wipe; the scan
 * pipeline (`lib/useScanPipeline`) owns everything about one scan. This file
 * hands both to the screens and starts them. New state belongs in a
 * composable that registers with the session's hooks, not here.
 *
 * It deliberately never shows a holder's name (the delta is PII-free by
 * design), never takes payment (ADR-0018) and never closes the door for a
 * stale feed (it degrades to signature-only and says so).
 */

const scanScreen = ref<InstanceType<typeof ScanScreen> | null>(null);

const session = useDoorSession();
const pipeline = useScanPipeline(session, {
    resume: () => scanScreen.value?.resume(),
});

const {
    ready,
    deviceToken,
    context,
    unreachable,
    revokedNotice,
    invalidLink,
    pairFailed,
    eventName,
    checkpointName,
    syncState,
    pendingCount,
    sync,
} = session;
const {
    scanDirection,
    verdict,
    answers,
    soundOn,
    rejected,
    rejectedOpen,
    rejectedUnseen,
    overlayOpen,
    onCode,
    onOverlayCode,
    answerCheck,
    closeVerdict,
    openRejected,
    closeRejected,
    toggleSound,
} = pipeline;

const screen = computed<'pairing' | 'scan'>(() =>
    ready.value && context.value !== null ? 'scan' : 'pairing',
);

/** The operator's own pairing (camera or paste field): a real tap, so audio may start. */
function onPairRequested(token: string): void {
    unlockAudio();
    void session.pair(token);
}

// A device reopened from the home screen has not been tapped yet, and would
// stay silent through every auto-closing green: the first touch unlocks audio.
function unlockOnFirstTouch(): void {
    unlockAudio();
}

onMounted(async () => {
    document.addEventListener('pointerdown', unlockOnFirstTouch, {
        once: true,
    });
    await pipeline.loadSound();
    await session.start();
});

onUnmounted(() => {
    document.removeEventListener('pointerdown', unlockOnFirstTouch);
    session.stop();
});
</script>

<template>
    <div class="door">
        <PairingScreen
            v-if="ready && screen === 'pairing'"
            :connecting="deviceToken !== null && !unreachable"
            :unreachable="unreachable"
            :revoked="revokedNotice"
            :invalid-link="invalidLink"
            :pair-failed="pairFailed"
            @pair="onPairRequested"
            @retry="sync"
        />
        <template v-else-if="ready">
            <ScanScreen
                ref="scanScreen"
                v-model:direction="scanDirection"
                :event-name="eventName"
                :checkpoint-name="checkpointName"
                :sync-state="syncState"
                :queued="pendingCount"
                :rejected-unseen="rejectedUnseen"
                :rejected-total="rejected.length"
                :sheet-open="rejectedOpen"
                :verdict="verdict"
                :sound-on="soundOn"
                :overlay-open="overlayOpen"
                @code="onCode"
                @open-rejected="openRejected"
                @toggle-sound="toggleSound"
            />
            <!-- The click reaches the overlay's own handler too (fallthrough):
                 the first tap on any verdict unlocks the audio context. -->
            <VerdictOverlay
                v-if="verdict"
                :key="verdict.clientScanId"
                :verdict="verdict"
                :answers="answers"
                @click="unlockAudio()"
                @answer="answerCheck"
                @continue="closeVerdict"
                @close="closeVerdict"
                @code="onOverlayCode"
            />
            <RejectedList
                v-if="rejectedOpen"
                :items="rejected"
                @close="closeRejected"
            />
        </template>
    </div>
</template>

<style scoped>
/* Semantic tokens only (ADR-0008, .ai/rules/resources.md). The token
   definitions are imported by `entrance-client.ts` so this bundle carries its
   own copy — a door tablet booting from cache with no uplink cannot rely on
   any stylesheet the rest of the app would have loaded for it. */
.door {
    min-height: 100vh;
    background: var(--surface);
    color: var(--text);
    font-family: var(--font-sans);
}
</style>
