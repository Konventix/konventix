import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref, shallowRef } from 'vue';
import { useAppUpdate } from './useAppUpdate';
import type { UpdateEnvironment, UpdateSession } from './useAppUpdate';

class FakeTarget {
    private listeners = new Map<string, Set<() => void>>();

    addEventListener(type: string, fn: () => void): void {
        const set = this.listeners.get(type) ?? new Set();
        set.add(fn);
        this.listeners.set(type, set);
    }

    removeEventListener(type: string, fn: () => void): void {
        this.listeners.get(type)?.delete(fn);
    }

    emit(type: string): void {
        [...(this.listeners.get(type) ?? [])].forEach((fn) => fn());
    }
}

class FakeWorker extends FakeTarget {
    state = 'installing';
    postMessage = vi.fn();
}

class FakeRegistration extends FakeTarget {
    waiting: FakeWorker | null = null;
    installing: FakeWorker | null = null;
    update = vi.fn(async () => undefined);
}

class FakeContainer extends FakeTarget {
    controller: object | null = {};
}

function setup(
    options: {
        pending?: number;
        online?: boolean;
        registration?: FakeRegistration | null;
        controller?: object | null;
    } = {},
) {
    const registration = shallowRef(
        options.registration === undefined
            ? new FakeRegistration()
            : options.registration,
    );
    const container = new FakeContainer();

    if (options.controller !== undefined) {
        container.controller = options.controller;
    }

    const pendingCount = ref(options.pending ?? 0);
    const requestFlush = vi.fn(async () => {
        pendingCount.value = 0;
    });
    const session = { pendingCount, requestFlush } as UpdateSession;
    const reload = vi.fn();
    const state = { online: options.online ?? true, now: Date.now() };
    const environment: Partial<UpdateEnvironment> = {
        registration: registration as UpdateEnvironment['registration'],
        container: container as unknown as UpdateEnvironment['container'],
        reload,
        isOnline: () => state.online,
        now: () => state.now,
    };
    const scope = effectScope();
    const update = scope.run(() => useAppUpdate(session, environment))!;

    return { registration, container, session, reload, state, scope, update };
}

function install(reg: FakeRegistration): FakeWorker {
    const worker = new FakeWorker();
    reg.installing = worker;
    reg.emit('updatefound');
    worker.state = 'installed';
    worker.emit('statechange');

    return worker;
}

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('useAppUpdate detection', () => {
    it('is available when a worker is already waiting on load', () => {
        const reg = new FakeRegistration();
        reg.waiting = new FakeWorker();
        const { update, scope } = setup({ registration: reg });

        expect(update.updateAvailable.value).toBe(true);
        scope.stop();
    });

    it('is available after updatefound reaches installed with a controller', () => {
        const { registration, update, scope } = setup();

        expect(update.updateAvailable.value).toBe(false);
        install(registration.value!);

        expect(update.updateAvailable.value).toBe(true);
        scope.stop();
    });

    it('is not available for the first install (no controller)', () => {
        const { registration, update, scope } = setup({ controller: null });

        install(registration.value!);

        expect(update.updateAvailable.value).toBe(false);
        scope.stop();
    });

    it('picks up a registration that arrives later', async () => {
        const { registration, update, scope } = setup({ registration: null });
        const reg = new FakeRegistration();
        reg.waiting = new FakeWorker();

        registration.value = reg;
        await nextTick();

        expect(update.updateAvailable.value).toBe(true);
        scope.stop();
    });

    it('drops the banner when the waiting worker turns redundant', () => {
        const { registration, update, scope } = setup();
        const worker = install(registration.value!);

        worker.state = 'redundant';
        worker.emit('statechange');

        expect(update.updateAvailable.value).toBe(false);
        scope.stop();
    });
});

describe('useAppUpdate action', () => {
    it('says "sync first" while scans are pending and flushes them', async () => {
        const { registration, update, session, scope } = setup({ pending: 3 });
        const worker = install(registration.value!);

        expect(update.action.value).toBe('sync');
        await update.perform();

        expect(session.requestFlush).toHaveBeenCalledOnce();
        expect(worker.postMessage).not.toHaveBeenCalled();
        expect(update.action.value).toBe('update');
        scope.stop();
    });

    it('posts SKIP_WAITING and reloads exactly once on controllerchange', async () => {
        const { registration, container, reload, update, scope } = setup();
        const worker = install(registration.value!);

        await update.perform();
        await update.perform();

        expect(worker.postMessage).toHaveBeenCalledOnce();
        expect(worker.postMessage).toHaveBeenCalledWith({
            type: 'SKIP_WAITING',
        });
        expect(reload).not.toHaveBeenCalled();

        container.emit('controllerchange');
        container.emit('controllerchange');

        expect(reload).toHaveBeenCalledOnce();
        scope.stop();
    });

    it('lets the operator retry when the worker never takes over', async () => {
        const { registration, update, scope } = setup();
        const worker = install(registration.value!);

        await update.perform();
        expect(update.applying.value).toBe(true);

        vi.advanceTimersByTime(10_000);
        expect(update.applying.value).toBe(false);

        await update.perform();
        expect(worker.postMessage).toHaveBeenCalledTimes(2);
        scope.stop();
    });
});

describe('useAppUpdate periodic checks', () => {
    it('updates every 30 minutes while online', () => {
        const { registration, scope } = setup();

        vi.advanceTimersByTime(30 * 60 * 1000);

        expect(registration.value!.update).toHaveBeenCalledOnce();
        scope.stop();
    });

    it('does not update while offline', () => {
        const { registration, state, scope } = setup({ online: false });

        vi.advanceTimersByTime(30 * 60 * 1000);
        expect(registration.value!.update).not.toHaveBeenCalled();

        state.online = true;
        vi.advanceTimersByTime(30 * 60 * 1000);
        expect(registration.value!.update).toHaveBeenCalledOnce();
        scope.stop();
    });

    it('checks on becoming visible, at most every 5 minutes', () => {
        const fakeDocument = Object.assign(new FakeTarget(), {
            visibilityState: 'visible',
        });
        vi.stubGlobal('document', fakeDocument);
        const { registration, state, scope } = setup();
        const visible = (): void => fakeDocument.emit('visibilitychange');

        state.now += 60_000;
        visible();
        expect(registration.value!.update).not.toHaveBeenCalled();

        state.now += 5 * 60_000;
        visible();
        expect(registration.value!.update).toHaveBeenCalledOnce();

        state.now += 60_000;
        visible();
        expect(registration.value!.update).toHaveBeenCalledOnce();
        scope.stop();
    });

    it('stops its timer with the scope', () => {
        const { registration, scope } = setup();

        scope.stop();
        vi.advanceTimersByTime(60 * 60 * 1000);

        expect(registration.value!.update).not.toHaveBeenCalled();
    });
});
