import { computed, ref } from 'vue';
import { DeviceRejectedError } from './sync';
import type { DoorSession } from './useDoorSession';

/** What the reset dialog needs of the session (a fake fits in tests). */
export type ResetSession = Pick<
    DoorSession,
    'pendingCount' | 'requestFlush' | 'resetDevice' | 'api'
>;

export type ResetOutcome = 'reset' | 'unreachable';

/**
 * Choice 1 of the reset dialog: the device revokes its own token, then wipes.
 * A 401 means the token is already revoked, which is the point, so it goes on
 * to the wipe. Any other failure (network, timeout, 5xx) wipes nothing and
 * says so: the caller offers "this device only" or cancel, never a silent
 * fallback.
 */
export async function revokeThenReset(
    revoke: () => Promise<void>,
    reset: () => Promise<void>,
): Promise<ResetOutcome> {
    try {
        await revoke();
    } catch (error) {
        if (!(error instanceof DeviceRejectedError)) {
            return 'unreachable';
        }
    }

    await reset();

    return 'reset';
}

/**
 * The state behind the "Reset device" dialog (scan screen top bar): whether
 * it is open, whether the server could not be reached, and the unsynced-scan
 * warning. Does not block a reset over unsynced scans, the operator may be
 * holding a broken device, it only makes the loss explicit and offers a sync.
 */
export function useResetDevice(session: ResetSession) {
    const open = ref(false);
    const busy = ref(false);
    const syncing = ref(false);
    const unreachable = ref(false);

    const unsynced = computed(() => session.pendingCount.value);
    const warnUnsynced = computed(() => unsynced.value > 0);

    function openDialog(): void {
        unreachable.value = false;
        open.value = true;
    }

    function close(): void {
        if (!busy.value) {
            open.value = false;
            unreachable.value = false;
        }
    }

    async function syncNow(): Promise<void> {
        if (syncing.value || busy.value) {
            return;
        }

        syncing.value = true;

        try {
            await session.requestFlush();
        } catch {
            // The count stays and the warning with it; nothing else to say.
        } finally {
            syncing.value = false;
        }
    }

    /**
     * Runs one reset path. Whatever happens, the dialog stops resting; it
     * stays open only to offer local-only after an unreachable server. A
     * failed wipe is logged: `resetDevice()` has already shown the pairing
     * screen by then, so there is nothing left to offer.
     */
    async function run(work: () => Promise<ResetOutcome>): Promise<void> {
        if (busy.value) {
            return;
        }

        busy.value = true;
        unreachable.value = false;

        let keepOpen = false;

        try {
            keepOpen = (await work()) === 'unreachable';
        } catch (error) {
            console.error(error);
        } finally {
            unreachable.value = keepOpen;
            open.value = keepOpen;
            busy.value = false;
        }
    }

    function revokeAndReset(): Promise<void> {
        return run(() =>
            revokeThenReset(
                () => session.api.value.revokeSelf(),
                () => session.resetDevice(),
            ),
        );
    }

    function resetLocalOnly(): Promise<void> {
        return run(async () => {
            await session.resetDevice();

            return 'reset';
        });
    }

    return {
        open,
        busy,
        syncing,
        unreachable,
        unsynced,
        warnUnsynced,
        openDialog,
        close,
        syncNow,
        revokeAndReset,
        resetLocalOnly,
    };
}
