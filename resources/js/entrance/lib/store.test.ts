import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * The store opens one IndexedDB connection per page and gives it up when
 * another tab wants to upgrade the schema (otherwise the upgrade is blocked
 * and the door stays blank). There is no IndexedDB in the test environment,
 * so this drives a minimal stand-in that records opens and closes.
 */
type FakeDb = {
    close: ReturnType<typeof vi.fn>;
    onversionchange: (() => void) | null;
    onclose: (() => void) | null;
    objectStoreNames: { contains: () => boolean } & string[];
    createObjectStore: () => void;
    transaction: () => { objectStore: () => { get: () => unknown } };
};

let opens: FakeDb[];

function fakeIndexedDb() {
    return {
        open: vi.fn(() => {
            const db: FakeDb = {
                close: vi.fn(),
                onversionchange: null,
                onclose: null,
                objectStoreNames: Object.assign([] as string[], {
                    contains: () => true,
                }),
                createObjectStore: () => undefined,
                transaction: () => ({
                    objectStore: () => ({
                        get: () => {
                            const request: {
                                result: unknown;
                                onsuccess: (() => void) | null;
                                onerror: (() => void) | null;
                            } = { result: 'v', onsuccess: null, onerror: null };
                            queueMicrotask(() => request.onsuccess?.());

                            return request;
                        },
                    }),
                }),
            };
            opens.push(db);
            const request: {
                result: FakeDb;
                onsuccess: (() => void) | null;
                onupgradeneeded: (() => void) | null;
                onerror: (() => void) | null;
                onblocked: (() => void) | null;
            } = {
                result: db,
                onsuccess: null,
                onupgradeneeded: null,
                onerror: null,
                onblocked: null,
            };
            queueMicrotask(() => request.onsuccess?.());

            return request;
        }),
    };
}

beforeEach(() => {
    vi.resetModules();
    opens = [];
    vi.stubGlobal('indexedDB', fakeIndexedDb());
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('store connection', () => {
    it('opens one connection for any number of calls', async () => {
        const { getState } = await import('./store');

        await Promise.all([getState('a'), getState('b')]);
        await getState('c');

        expect(opens).toHaveLength(1);
    });

    it('closes on versionchange and reloads, then reopens on demand', async () => {
        const reload = vi.fn();
        vi.stubGlobal('location', { reload });
        const { getState } = await import('./store');

        await getState('a');
        opens[0].onversionchange?.();

        expect(opens[0].close).toHaveBeenCalledTimes(1);
        expect(reload).toHaveBeenCalledTimes(1);

        await getState('a');

        expect(opens).toHaveLength(2);
    });
});
