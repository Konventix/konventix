import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive, ref } from 'vue';
import { createGeneration } from './generation';
import type { DoorSession } from './useDoorSession';

/**
 * The typed names through the real store (#671): written on Confirm, back
 * after a reload, and gone after `wipeAll`, which clears every object store
 * (revocation, Reset device, any 401). A small in-memory IndexedDB stands in
 * for the browser's; the stores outlive `vi.resetModules()` like the disk does.
 */
function memoryIndexedDb() {
    const stores = new Map<string, Map<unknown, unknown>>();
    const names = Object.assign([] as string[], {
        contains: (name: string) => stores.has(name),
    });

    const request = <T>(run: () => T) => {
        const req: {
            result: T | undefined;
            error: unknown;
            onsuccess: (() => void) | null;
            onerror: (() => void) | null;
        } = { result: undefined, error: null, onsuccess: null, onerror: null };
        queueMicrotask(() => {
            req.result = run();
            req.onsuccess?.();
        });

        return req;
    };

    const db = {
        objectStoreNames: names,
        close: () => undefined,
        onversionchange: null,
        onclose: null,
        createObjectStore: (name: string) => {
            stores.set(name, new Map());
            names.push(name);

            return { createIndex: () => undefined };
        },
        transaction: (scope: string | string[]) => {
            const tx: {
                oncomplete: (() => void) | null;
                onerror: (() => void) | null;
                onabort: (() => void) | null;
                objectStore: (name: string) => unknown;
            } = {
                oncomplete: null,
                onerror: null,
                onabort: null,
                objectStore: (name: string) => {
                    const map = stores.get(name) as Map<unknown, unknown>;

                    return {
                        get: (key: unknown) => request(() => map.get(key)),
                        put: (value: unknown, key: unknown) =>
                            request(() => {
                                // The browser clones the value: a Vue proxy throws here, as it does there.
                                map.set(key, structuredClone(value));

                                return key;
                            }),
                        delete: (key: unknown) =>
                            request(() => {
                                map.delete(key);
                            }),
                        getAll: () => request(() => [...map.values()]),
                        clear: () => map.clear(),
                    };
                },
            };
            void scope;
            queueMicrotask(() => queueMicrotask(() => tx.oncomplete?.()));

            return tx;
        },
    };

    return {
        stores,
        open: () => {
            const req: {
                result: typeof db;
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
            queueMicrotask(() => {
                if (names.length === 0) {
                    req.onupgradeneeded?.();
                }

                req.onsuccess?.();
            });

            return req;
        },
    };
}

/** One page load: fresh modules over the same disk, a session that runs what the lists register. */
async function loadPage() {
    vi.resetModules();
    const store = await import('./store');
    const { useDoorLists } = await import('./useDoorLists');
    const hydrate: Array<() => Promise<void>> = [];
    const generation = createGeneration();
    const session = {
        generation,
        deviceToken: ref<string | null>('tok'),
        onReset: () => undefined,
        onHydrate: (fn: () => Promise<void>) => hydrate.push(fn),
        onDeltaEntry: () => undefined,
        onDelta: () => undefined,
    } as unknown as DoorSession;
    const lists = useDoorLists(session);

    return { store, lists, hydrate: () => hydrate[0]() };
}

beforeEach(() => {
    vi.stubGlobal('indexedDB', memoryIndexedDb());
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('saved names in the store', () => {
    it('are there again after a reload, latest use first', async () => {
        const first = await loadPage();
        await first.lists.confirmNameTag({ user_id: null, label: 'Kim' }, true);
        await first.lists.confirmNameTag(
            { user_id: null, label: 'Adam' },
            true,
        );

        const second = await loadPage();
        await second.hydrate();

        expect(second.lists.savedNames.value).toEqual(['Adam', 'Kim']);
    });

    it('are stored from the reactive tag the sheet hands over (IndexedDB cannot clone a proxy)', async () => {
        const page = await loadPage();
        const tag = reactive({ user_id: null as string | null, label: 'Kim' });

        await page.lists.confirmNameTag(tag, true);

        expect(await page.store.getState('name_tag')).toEqual({
            user_id: null,
            label: 'Kim',
        });
        expect(await page.store.getState('saved_names')).toEqual(['Kim']);
    });

    it('are not stored while only typed or when the confirm does not ask', async () => {
        const first = await loadPage();
        await first.lists.confirmNameTag({ user_id: null, label: 'Scan123' });

        expect(await first.store.getState('saved_names')).toBeUndefined();
    });

    it('stay out of storage after a forget, and leave the name tag stored', async () => {
        const first = await loadPage();
        await first.lists.confirmNameTag({ user_id: null, label: 'Kim' }, true);
        await first.lists.removeSavedName('Kim');

        const second = await loadPage();
        await second.hydrate();

        expect(second.lists.savedNames.value).toEqual([]);
        expect(second.lists.nameTag.value).toEqual({
            user_id: null,
            label: 'Kim',
        });
    });

    it('are gone after wipeAll, in every store', async () => {
        const first = await loadPage();
        await first.lists.confirmNameTag({ user_id: null, label: 'Kim' }, true);
        expect(await first.store.getState('saved_names')).toEqual(['Kim']);

        await first.store.wipeAll();

        const second = await loadPage();
        await second.hydrate();

        expect(second.lists.savedNames.value).toEqual([]);
        expect(await second.store.getState('saved_names')).toBeUndefined();
        expect(await second.store.getState('name_tag')).toBeUndefined();
    });
});
