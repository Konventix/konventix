import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref } from 'vue';
import { DeviceRejectedError, EntranceApi, EntranceApiError } from './sync';
import { revokeThenReset, useResetDevice } from './useResetDevice';
import type { ResetSession } from './useResetDevice';

afterEach(() => vi.unstubAllGlobals());

function fakeSession(
    revokeSelf: () => Promise<void>,
    pending = 0,
): { session: ResetSession; resetDevice: ReturnType<typeof vi.fn> } {
    const resetDevice = vi.fn(async () => undefined);

    return {
        resetDevice,
        session: {
            pendingCount: ref(pending),
            requestFlush: vi.fn(async () => undefined),
            resetDevice,
            api: ref({ revokeSelf }) as unknown as ResetSession['api'],
        },
    };
}

function flow(session: ResetSession) {
    return effectScope().run(() => useResetDevice(session))!;
}

describe('revokeThenReset', () => {
    it('resets after a successful revocation', async () => {
        const reset = vi.fn(async () => undefined);

        await expect(
            revokeThenReset(async () => undefined, reset),
        ).resolves.toBe('reset');
        expect(reset).toHaveBeenCalledOnce();
    });

    it('treats a 401 as already revoked and resets', async () => {
        const reset = vi.fn(async () => undefined);

        await expect(
            revokeThenReset(
                () => Promise.reject(new DeviceRejectedError('tok')),
                reset,
            ),
        ).resolves.toBe('reset');
        expect(reset).toHaveBeenCalledOnce();
    });

    it.each([
        ['network failure', new TypeError('Failed to fetch')],
        ['timeout', new DOMException('aborted', 'AbortError')],
        ['server error', new EntranceApiError('boom', 503)],
    ])('wipes nothing on a %s', async (_name, error) => {
        const reset = vi.fn(async () => undefined);

        await expect(
            revokeThenReset(() => Promise.reject(error), reset),
        ).resolves.toBe('unreachable');
        expect(reset).not.toHaveBeenCalled();
    });
});

describe('useResetDevice', () => {
    it('closes the dialog after a revoke-and-reset', async () => {
        const { session, resetDevice } = fakeSession(async () => undefined);
        const reset = flow(session);

        reset.openDialog();
        await reset.revokeAndReset();

        expect(resetDevice).toHaveBeenCalledOnce();
        expect(reset.open.value).toBe(false);
        expect(reset.unreachable.value).toBe(false);
    });

    it('offers local-only after a failure and keeps the dialog open', async () => {
        const { session, resetDevice } = fakeSession(() =>
            Promise.reject(new TypeError('offline')),
        );
        const reset = flow(session);

        reset.openDialog();
        await reset.revokeAndReset();

        expect(resetDevice).not.toHaveBeenCalled();
        expect(reset.open.value).toBe(true);
        expect(reset.unreachable.value).toBe(true);

        await reset.resetLocalOnly();

        expect(resetDevice).toHaveBeenCalledOnce();
        expect(reset.open.value).toBe(false);
    });

    it('resets locally without calling the server', async () => {
        const revokeSelf = vi.fn(async () => undefined);
        const { session, resetDevice } = fakeSession(revokeSelf);
        const reset = flow(session);

        reset.openDialog();
        await reset.resetLocalOnly();

        expect(revokeSelf).not.toHaveBeenCalled();
        expect(resetDevice).toHaveBeenCalledOnce();
    });

    it('warns about unsynced scans only while some are pending, and never blocks', async () => {
        const { session, resetDevice } = fakeSession(async () => undefined, 3);
        const reset = flow(session);

        expect(reset.warnUnsynced.value).toBe(true);
        expect(reset.unsynced.value).toBe(3);

        (session.pendingCount as { value: number }).value = 0;
        expect(reset.warnUnsynced.value).toBe(false);

        (session.pendingCount as { value: number }).value = 3;
        await reset.resetLocalOnly();
        expect(resetDevice).toHaveBeenCalledOnce();
    });

    it('syncs through the session flush', async () => {
        const { session } = fakeSession(async () => undefined, 2);
        const reset = flow(session);

        await reset.syncNow();

        expect(session.requestFlush).toHaveBeenCalledOnce();
        expect(reset.syncing.value).toBe(false);
    });
});

describe('useResetDevice with a failing wipe', () => {
    it.each(['revokeAndReset', 'resetLocalOnly'] as const)(
        '%s closes the dialog and swallows the rejection',
        async (path) => {
            vi.spyOn(console, 'error').mockImplementation(() => undefined);
            const { session } = fakeSession(async () => undefined);
            (session.resetDevice as ReturnType<typeof vi.fn>).mockRejectedValue(
                new Error('idb'),
            );
            const reset = flow(session);

            reset.openDialog();
            await expect(reset[path]()).resolves.toBeUndefined();

            expect(reset.open.value).toBe(false);
            expect(reset.busy.value).toBe(false);
            expect(reset.unreachable.value).toBe(false);
        },
    );
});

describe('EntranceApi.revokeSelf', () => {
    it('posts to the revoke endpoint with the bearer token and accepts 204', async () => {
        const fetchMock = vi.fn(
            async () => new Response(null, { status: 204 }),
        );
        vi.stubGlobal('fetch', fetchMock);

        await new EntranceApi('https://x.test', 'tok').revokeSelf();

        const [url, init] = fetchMock.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe('https://x.test/api/entrance/device/revoke');
        expect(init.method).toBe('POST');
        expect((init.headers as Record<string, string>).Authorization).toBe(
            'Bearer tok',
        );
    });

    it('throws DeviceRejectedError on 401', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status: 401 })),
        );

        await expect(
            new EntranceApi('https://x.test', 'tok').revokeSelf(),
        ).rejects.toBeInstanceOf(DeviceRejectedError);
    });
});
