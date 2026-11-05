<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { unlockAudio } from './lib/feedback';
import { useAppUpdate } from './lib/useAppUpdate';
import { useDoorLists } from './lib/useDoorLists';
import { useDoorLock } from './lib/useDoorLock';
import { useDoorPickup } from './lib/useDoorPickup';
import { useDoorSearch } from './lib/useDoorSearch';
import { useDoorSession } from './lib/useDoorSession';
import { useDoorUndo } from './lib/useDoorUndo';
import { useResetDevice } from './lib/useResetDevice';
import { useScanPipeline } from './lib/useScanPipeline';
import LockScreen from './screens/LockScreen.vue';
import NameTagSheet from './screens/NameTagSheet.vue';
import PairingScreen from './screens/PairingScreen.vue';
import PickupSheet from './screens/PickupSheet.vue';
import RejectedList from './screens/RejectedList.vue';
import ResetDeviceSheet from './screens/ResetDeviceSheet.vue';
import ScanScreen from './screens/ScanScreen.vue';
import SearchSheet from './screens/SearchSheet.vue';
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
 * stale feed (it degrades to signature-only and says so). At a checkpoint
 * that is a pickup point it also hands over pre-ordered goods, online only
 * (ADR-0087 point 6, `PickupSheet`); a pickup QR is never a ticket scan.
 */

const scanScreen = ref<InstanceType<typeof ScanScreen> | null>(null);

const session = useDoorSession();
const lists = useDoorLists(session);
const pipeline = useScanPipeline(
    session,
    { resume: () => scanScreen.value?.resume() },
    lists,
);
const search = useDoorSearch(session, pipeline, lists);
const pickup = useDoorPickup(pipeline, lists);
const { onUndo } = useDoorUndo(session, pipeline, lists);
const reset = useResetDevice(session);
const appUpdate = useAppUpdate(session);
const doorLock = useDoorLock(session);
const lockWrong = ref(false);
const isLocked = doorLock.locked;
const { crew, nameTag, nameTagOpen, savedNames } = lists;

const {
    ready,
    deviceToken,
    context,
    api,
    unreachable,
    revokedNotice,
    invalidLink,
    pairFailed,
    eventName,
    checkpointName,
    stationLabel,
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
    scanHistory,
    rejectedOpen,
    searchOpen,
    pickupOpen,
    pickupScan,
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

const screen = computed<'pairing' | 'name' | 'scan'>(() => {
    // `ready` is true once hydrate() has read IndexedDB, so the sheet never
    // flashes for a device whose tag is still being loaded.
    if (!ready.value || context.value === null) {
        return 'pairing';
    }

    return nameTag.value === null ? 'name' : 'scan';
});

/**
 * The PIN lock (#657): every way into the door goes through here, so a code
 * that arrives while it is locked (a late camera frame, a wedge burst) is
 * dropped, and one that is accepted counts as activity for the idle timer.
 */
function onCodeUnlocked(code: string): void {
    if (doorLock.locked.value) {
        return;
    }

    doorLock.touch();
    void onCode(code);
}

function onOverlayCodeUnlocked(code: string): void {
    if (doorLock.locked.value) {
        return;
    }

    doorLock.touch();
    void onOverlayCode(code);
}

async function onUnlock(pin: string): Promise<void> {
    lockWrong.value = false;

    const result = await doorLock.submit(pin);

    lockWrong.value = result === 'wrong' || result === 'wait';
}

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
    doorLock.start();
});

onUnmounted(() => {
    document.removeEventListener('pointerdown', unlockOnFirstTouch);
    doorLock.stop();
    session.stop();
});
</script>

<template>
    <div :class="['door', { 'has-update': appUpdate.updateAvailable.value }]">
        <!-- In flow above every screen, so it never covers the top bar (reset
             button) or the verdict; the scan screen shrinks by its height. -->
        <div
            v-if="ready && !isLocked && appUpdate.updateAvailable.value"
            class="update"
            role="status"
            data-test="update-banner"
        >
            <span>{{ $t('New version available') }}</span>
            <button
                type="button"
                class="update-btn"
                data-test="update-button"
                :disabled="appUpdate.applying.value || appUpdate.syncing.value"
                @click="appUpdate.perform()"
            >
                {{
                    appUpdate.applying.value
                        ? $t('Updating…')
                        : appUpdate.syncing.value
                          ? $t('Syncing…')
                          : appUpdate.action.value === 'sync'
                            ? $t('Sync first')
                            : $t('Update')
                }}
            </button>
        </div>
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
                v-if="screen === 'scan'"
                ref="scanScreen"
                v-model:direction="scanDirection"
                :event-name="eventName"
                :checkpoint-name="checkpointName"
                :station-label="stationLabel"
                :sync-state="syncState"
                :queued="pendingCount"
                :rejected-unseen="rejectedUnseen"
                :rejected-total="rejected.length"
                :sheet-open="rejectedOpen || reset.open.value || isLocked"
                :verdict="verdict"
                :sound-on="soundOn"
                :overlay-open="overlayOpen || reset.open.value || isLocked"
                :history="scanHistory"
                :locked="isLocked"
                :lock-available="doorLock.canLock.value"
                :lock-unavailable="doorLock.unavailable.value"
                @lock="doorLock.lock"
                @undo="(id, settled) => void onUndo(id).then(settled)"
                @code="onCodeUnlocked"
                @open-rejected="openRejected"
                @toggle-sound="toggleSound"
                @open-reset="reset.openDialog"
            >
                <template #name-tag>
                    <button
                        type="button"
                        class="tag-btn"
                        data-test="name-tag-button"
                        :aria-label="
                            $t('Name tag: :name', {
                                name: nameTag?.label ?? '',
                            })
                        "
                        @click="lists.openNameTag"
                    >
                        {{ nameTag?.label ?? $t('Name tag') }}
                    </button>
                </template>
                <template #search>
                    <div class="actions">
                        <button
                            type="button"
                            class="search-btn"
                            data-test="search-button"
                            @click="search.openSearch"
                        >
                            {{ $t('Search') }}
                        </button>
                        <button
                            v-if="pickup.handsOverPickups.value"
                            type="button"
                            class="search-btn"
                            data-test="pickup-button"
                            @click="pickup.openPickup"
                        >
                            {{ $t('Pickup') }}
                        </button>
                    </div>
                </template>
            </ScanScreen>
            <NameTagSheet
                v-if="(screen === 'name' || nameTagOpen) && !isLocked"
                :crew="crew"
                :saved-names="savedNames"
                :current="nameTag"
                :required="screen === 'name'"
                @confirm="lists.confirmNameTag"
                @remove="lists.removeSavedName"
                @close="lists.closeNameTag"
            />
            <SearchSheet
                v-if="searchOpen && screen === 'scan' && !isLocked"
                :api="api"
                :online="syncState !== 'offline'"
                :operator="search.operatorTag.value"
                :history="search.searchHistory.value"
                :covered="verdict !== null || nameTagOpen"
                @close="search.closeSearch"
                @verdict="search.onSearchVerdict"
                @offline-scan="search.onOfflineScan"
                @device-rejected="session.handleRevoked"
            />
            <PickupSheet
                v-if="pickupOpen && screen === 'scan' && !isLocked"
                :api="api"
                :online="syncState !== 'offline'"
                :operator="pickup.operatorTag.value"
                :scanned="pickupScan"
                :covered="verdict !== null || nameTagOpen"
                @close="pickup.closePickup"
                @device-rejected="session.handleRevoked"
            />
            <!-- The click reaches the overlay's own handler too (fallthrough):
                 the first tap on any verdict unlocks the audio context. -->
            <VerdictOverlay
                v-if="verdict && screen === 'scan' && !isLocked"
                :key="verdict.clientScanId"
                :verdict="verdict"
                :answers="answers"
                @click="unlockAudio()"
                @answer="answerCheck"
                @continue="closeVerdict"
                @close="closeVerdict"
                @code="onOverlayCodeUnlocked"
            />
            <ResetDeviceSheet
                v-if="reset.open.value && screen === 'scan' && !isLocked"
                :unsynced="reset.unsynced.value"
                :syncing="reset.syncing.value"
                :busy="reset.busy.value"
                :unreachable="reset.unreachable.value"
                @sync="reset.syncNow"
                @revoke="reset.revokeAndReset"
                @local="reset.resetLocalOnly"
                @close="reset.close"
            />
            <RejectedList
                v-if="rejectedOpen && screen === 'scan' && !isLocked"
                :items="rejected"
                @close="closeRejected"
            />
            <!-- Last, and above every sheet: nothing behind it is reachable (#657). -->
            <LockScreen
                v-if="isLocked && screen !== 'pairing'"
                :busy="doorLock.checking.value"
                :wait-seconds="doorLock.waitSeconds.value"
                :wrong="lockWrong"
                @submit="onUnlock"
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

.door.has-update {
    display: flex;
    flex-direction: column;
    height: 100dvh;
}
.door.has-update :deep(.scan) {
    height: auto;
    flex: 1;
    min-height: 0;
}
.update {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem 0.75rem;
    padding: 0.4rem 0.75rem;
    background: var(--surface-muted);
    border-bottom: 2px solid var(--accent);
    font-weight: 600;
}
.update-btn {
    min-height: 2.75rem;
    padding: 0.4rem 1rem;
    border: 2px solid var(--accent);
    border-radius: var(--radius);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}
.update-btn:disabled {
    opacity: 0.6;
    cursor: default;
}

.tag-btn {
    min-height: 2.5rem;
    padding: 0 0.9rem;
    max-width: 12rem;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    color: var(--text);
    background: var(--surface-muted);
    border: 1px solid var(--border);
    border-radius: 999px;
}

.actions {
    display: flex;
    gap: 0.5rem;
}
.search-btn {
    flex: 1;
    width: 100%;
    min-height: 3rem;
    padding: 0 1rem;
    font-size: 1.05rem;
    color: var(--text);
    background: var(--surface-muted);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
</style>
