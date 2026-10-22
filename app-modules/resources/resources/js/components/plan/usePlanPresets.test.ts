import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';

/**
 * D-RES-03: saved views are created, renamed and deleted through `useHttp`,
 * which does not reject for an answer it has a callback for — a 422 arrives in
 * `onError`, a 2xx in `onSuccess`. The list the page keeps must change only on
 * a real success: a refused name once closed the dialog and put the error body
 * into the select as a view.
 */
type Preset = Konventix.Resources.Data.PlanViewPresetData;
type Options = {
    onSuccess?: (response: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
};

/** What the next request answers: a body (2xx), validation errors (422) or a refusal (anything else). */
let next: { ok?: unknown; invalid?: Record<string, string>; refused?: true } =
    {};

function fakeHttp<T extends Record<string, unknown>>(data: T) {
    const http = {
        ...data,
        errors: {} as Record<string, string>,
        hasErrors: false,
        processing: false,
        clearErrors() {
            http.errors = {};
            http.hasErrors = false;
        },
        async request(options: Options = {}) {
            if (next.invalid) {
                http.errors = next.invalid;
                http.hasErrors = true;
                options.onError?.(next.invalid);

                return undefined;
            }

            if (next.refused) {
                throw new Error('HTTP 403');
            }

            options.onSuccess?.(next.ok);

            return next.ok;
        },
        post(_url: string, options?: Options) {
            return http.request(options);
        },
        put(_url: string, options?: Options) {
            return http.request(options);
        },
        delete(_url: string, options?: Options) {
            return http.request(options);
        },
    };

    return http;
}

vi.mock('@inertiajs/vue3', () => ({
    useHttp: (data: Record<string, unknown>) => fakeHttp(data),
}));
vi.mock('@/routes/admin/seating/plans/views', () => ({
    store: (plan: string) => ({ url: `/plans/${plan}/views` }),
}));
vi.mock('@/routes/admin/seating/views', () => ({
    update: (id: string) => ({ url: `/views/${id}` }),
    destroy: (id: string) => ({ url: `/views/${id}` }),
}));

const { usePlanPresets } = await import('./usePlanPresets');

function preset(id: string, name: string): Preset {
    return {
        id,
        planId: 'plan-1',
        name,
        quarterTurns: 2,
        panX: 100,
        panY: 200,
        zoom: 1.5,
        stationId: null,
        mine: true,
    };
}

const view = { panX: 100.4, panY: 199.6, zoom: 1.5 };

beforeEach(() => {
    next = {};
});

describe('saving a view', () => {
    it('adds the created view to the list and returns it', async () => {
        const presets = ref<Preset[]>([preset('a', 'Stage')]);
        const manager = usePlanPresets(presets);
        next = { ok: preset('b', 'Entrance') };

        const created = await manager.save('plan-1', 'Entrance', 2, view, null);

        expect(created?.id).toBe('b');
        expect(presets.value.map((p) => p.name)).toEqual(['Stage', 'Entrance']);
        expect(manager.error.value).toBeNull();
    });

    it('sends whole millimetres and the station it came from', async () => {
        const manager = usePlanPresets(ref<Preset[]>([]));
        next = { ok: preset('b', 'Entrance') };

        await manager.save('plan-1', 'Entrance', 3, view, 'st1');

        expect(manager.saving).toMatchObject({
            name: 'Entrance',
            quarterTurns: 3,
            panX: 100,
            panY: 200,
            zoom: 1.5,
            stationId: 'st1',
        });
    });

    it('keeps the list and leaves the message to the field when the name is refused', async () => {
        const presets = ref<Preset[]>([preset('a', 'Stage')]);
        const manager = usePlanPresets(presets);
        next = { invalid: { name: 'This plan already has a saved view.' } };

        const created = await manager.save('plan-1', 'stage', 0, view, null);

        expect(created).toBeNull();
        expect(presets.value).toHaveLength(1);
        expect(manager.saving.errors.name).toBe(
            'This plan already has a saved view.',
        );
        expect(manager.error.value).toBeNull();
    });

    it('keeps the list and says so when anything else goes wrong', async () => {
        const presets = ref<Preset[]>([]);
        const manager = usePlanPresets(presets);
        next = { refused: true };

        expect(await manager.save('plan-1', 'x', 0, view, null)).toBeNull();
        expect(presets.value).toEqual([]);
        expect(manager.error.value).toBe(
            'That did not work. Reload the page and try again.',
        );
    });
});

describe('renaming a view', () => {
    it('replaces the view in the list', async () => {
        const presets = ref<Preset[]>([preset('a', 'Stage'), preset('b', 'X')]);
        const manager = usePlanPresets(presets);
        next = { ok: preset('b', 'Entrance') };

        await manager.rename('b', 'Entrance');

        expect(presets.value.map((p) => p.name)).toEqual(['Stage', 'Entrance']);
    });

    it('keeps the list when the name is refused', async () => {
        const presets = ref<Preset[]>([preset('a', 'Stage')]);
        const manager = usePlanPresets(presets);
        next = { invalid: { name: 'taken' } };

        expect(await manager.rename('a', 'Stage')).toBeNull();
        expect(presets.value.map((p) => p.name)).toEqual(['Stage']);
        expect(manager.renaming.errors.name).toBe('taken');
    });
});

describe('deleting a view', () => {
    it('takes it out of the list', async () => {
        const presets = ref<Preset[]>([preset('a', 'Stage'), preset('b', 'X')]);
        const manager = usePlanPresets(presets);
        next = { ok: null };

        expect(await manager.remove('a')).toBe(true);
        expect(presets.value.map((p) => p.id)).toEqual(['b']);
    });

    it('keeps it when the server refuses and says so', async () => {
        const presets = ref<Preset[]>([preset('a', 'Stage')]);
        const manager = usePlanPresets(presets);
        next = { refused: true };

        expect(await manager.remove('a')).toBe(false);
        expect(presets.value).toHaveLength(1);
        expect(manager.error.value).not.toBeNull();
    });
});
