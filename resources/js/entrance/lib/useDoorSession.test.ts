import { describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { DeviceRejectedError } from './sync';
import { useDoorSession } from './useDoorSession';
import type { DoorSessionEnv } from './useDoorSession';

function gate(): { promise: Promise<void>; open: () => void } {
    let open!: () => void;
    const promise = new Promise<void>((resolve) => (open = resolve));

    return { promise, open };
}

/** A session driven inside an effect scope (its watcher needs one), with a fake store. */
function pairedSession(env: Partial<DoorSessionEnv>) {
    const scope = effectScope();
    const session = scope.run(() => useDoorSession(env))!;

    session.deviceToken.value = 'tok';
    session.eventId.value = 'evt';
    session.context.value = {
        event: { id: 'evt', name: 'Event', timezone: 'UTC' },
        checkpoint: { id: 'cp', name: 'Gate' },
        device: { label: 'Door 1', expires_at: null },
    };

    return { session, scope };
}

describe('useDoorSession revocation', () => {
    it('wipes once for two concurrent 401s and keeps the revoked notice', async () => {
        const wipeGate = gate();
        const wipe = vi.fn(async () => {
            await wipeGate.promise;

            return true;
        });
        const { session, scope } = pairedSession({
            wipeIfRejectedIsCurrent: wipe,
            getDeviceToken: async () => null,
        });
        const reset = vi.fn();
        session.onReset(reset);

        const reject = () =>
            session.guarded(() =>
                Promise.reject(new DeviceRejectedError('tok')),
            );
        const first = reject();
        const second = reject(); // still in flight: joins the first
        await Promise.resolve();
        wipeGate.open();
        await Promise.all([first, second]);

        // A late 401 for the token this window has already moved off.
        await reject();

        expect(wipe).toHaveBeenCalledTimes(1);
        expect(reset).toHaveBeenCalledTimes(1);
        expect(session.revokedNotice.value).toBe(true);
        expect(session.deviceToken.value).toBeNull();
        expect(session.context.value).toBeNull();

        scope.stop();
    });

    it('bumps the generation before the wipe finishes', async () => {
        const wipeGate = gate();
        const { session, scope } = pairedSession({
            wipeIfRejectedIsCurrent: async () => {
                await wipeGate.promise;

                return true;
            },
        });
        const gen = session.generation.current();

        const pending = session.handleRevoked('tok');

        expect(session.generation.isCurrent(gen)).toBe(false);

        wipeGate.open();
        await pending;

        scope.stop();
    });

    it('keeps the notice when the wipe already happened elsewhere', async () => {
        const { session, scope } = pairedSession({
            wipeIfRejectedIsCurrent: async () => false,
            getDeviceToken: async () => null,
        });

        await session.handleRevoked('tok');

        expect(session.revokedNotice.value).toBe(true);
        expect(session.deviceToken.value).toBeNull();

        scope.stop();
    });

    it('ignores a rejection of a token it no longer holds', async () => {
        const wipe = vi.fn(async () => true);
        const { session, scope } = pairedSession({
            wipeIfRejectedIsCurrent: wipe,
        });

        await session.handleRevoked('some-old-token');

        expect(wipe).not.toHaveBeenCalled();
        expect(session.revokedNotice.value).toBe(false);
        expect(session.deviceToken.value).toBe('tok');

        scope.stop();
    });

    it('resets every registered ref on the way back to pairing', () => {
        const { session, scope } = pairedSession({});
        const order: string[] = [];
        session.onReset(() => order.push('a'));
        session.onReset(() => order.push('b'));

        session.resetToPairing(false);

        expect(order).toEqual(['a', 'b']);
        expect(session.revokedNotice.value).toBe(false);

        scope.stop();
    });

    it('a throwing reset hook is logged and does not skip the others', () => {
        const { session, scope } = pairedSession({});
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        const later = vi.fn();
        session.onReset(() => {
            throw new Error('boom');
        });
        session.onReset(later);

        session.resetToPairing(true);

        expect(later).toHaveBeenCalledTimes(1);
        expect(error).toHaveBeenCalled();
        expect(session.revokedNotice.value).toBe(true);

        error.mockRestore();
        scope.stop();
    });

    it('start() after stop() registers no listeners', async () => {
        const { session, scope } = pairedSession({});
        const add = vi.fn();
        vi.stubGlobal('window', {
            addEventListener: add,
            removeEventListener: vi.fn(),
            clearInterval: vi.fn(),
        });

        session.stop();
        await session.start();

        expect(add).not.toHaveBeenCalled();

        vi.unstubAllGlobals();
        scope.stop();
    });
});

describe('useDoorSession resetDevice', () => {
    it('wipes and returns to pairing without the revoked notice', async () => {
        const wipeAll = vi.fn(async () => undefined);
        const { session, scope } = pairedSession({ wipeAll });
        const reset = vi.fn();
        session.onReset(reset);
        session.pendingCount.value = 4;
        const gen = session.generation.current();

        await session.resetDevice();

        expect(wipeAll).toHaveBeenCalledOnce();
        expect(reset).toHaveBeenCalledOnce();
        expect(session.generation.isCurrent(gen)).toBe(false);
        expect(session.revokedNotice.value).toBe(false);
        expect(session.deviceToken.value).toBeNull();
        expect(session.context.value).toBeNull();
        expect(session.pendingCount.value).toBe(0);

        scope.stop();
    });

    it('still shows the pairing screen when the wipe fails', async () => {
        const { session, scope } = pairedSession({
            wipeAll: () => Promise.reject(new Error('idb')),
        });

        await expect(session.resetDevice()).rejects.toThrow('idb');

        expect(session.deviceToken.value).toBeNull();
        expect(session.revokedNotice.value).toBe(false);

        scope.stop();
    });

    it('ignores a late 401 while the reset runs', async () => {
        const wipeGate = gate();
        const { session, scope } = pairedSession({
            wipeAll: () => wipeGate.promise,
            wipeIfRejectedIsCurrent: async () => true,
        });

        const pending = session.resetDevice();
        await session.handleRevoked('tok');
        wipeGate.open();
        await pending;

        expect(session.revokedNotice.value).toBe(false);

        scope.stop();
    });
});

describe('useDoorSession station', () => {
    it('words the station the delta names, and nothing without one (D-ADM-09)', () => {
        const { session, scope } = pairedSession({});

        // A server older than 0.35.0 sends no `station` at all.
        expect(session.stationLabel.value).toBeNull();

        session.context.value = {
            event: { id: 'evt', name: 'Event', timezone: 'UTC' },
            checkpoint: {
                id: 'cp',
                name: 'Gate',
                station: { name: 'Einlass Nord', type: 'checkin' },
            },
            device: { label: 'Door 1', expires_at: null },
        };

        expect(session.stationLabel.value).toBe(
            'Station: Einlass Nord (Check-in)',
        );

        // The station left the plan: the next delta says null.
        session.context.value = {
            event: { id: 'evt', name: 'Event', timezone: 'UTC' },
            checkpoint: { id: 'cp', name: 'Gate', station: null },
            device: { label: 'Door 1', expires_at: null },
        };

        expect(session.stationLabel.value).toBeNull();

        scope.stop();
    });
});
