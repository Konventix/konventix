// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import { hall } from './__fixtures__/orientationPlan';
import { memoryKey } from './planViewMemory';
import type { PlanViewState } from './usePlanViewState';
import { usePlanViewState, VIEW_SYNC_DELAY_MS } from './usePlanViewState';

/**
 * D-RES-03/04 on the page's state: the URL it arrives with, the device's last
 * view (read after mount, only with functional storage), the viewpoint label
 * that lasts only while the view is what it produces, and the quiet rewrite
 * of the address bar and the device's memory.
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type Station = Konventix.Resources.Data.StationData;
type Preset = Konventix.Resources.Data.PlanViewPresetData;

const second: Plan = { ...hall, id: 'plan-2', name: 'Upstairs' };
const plans = [hall, second];
const stage: Station = {
    id: 'st1',
    planId: 'plan-1',
    name: 'Stage',
    type: 'infopoint',
    xMm: 9000,
    yMm: 5000,
    headingDegrees: 180,
    active: true,
};
const entrance: Preset = {
    id: 'pr1',
    planId: 'plan-1',
    name: 'Entrance',
    quarterTurns: 1,
    panX: 3000,
    panY: 2000,
    zoom: 2,
    stationId: null,
    mine: true,
};

function consent(value: 'yes' | 'no' | 'unset'): void {
    document.cookie =
        value === 'unset'
            ? 'cookie_preferences=; max-age=0; path=/'
            : `cookie_preferences=functional=${value === 'yes' ? 1 : 0}; path=/`;
}

function mountState(
    search: string,
    options: {
        presets?: Preset[];
        stations?: Station[];
        surface?: string;
    } = {},
) {
    let state!: PlanViewState;
    const wrapper = mount(
        defineComponent({
            setup() {
                state = usePlanViewState({
                    eventId: 'event-1',
                    plans: () => plans,
                    stations: () => options.stations ?? [stage],
                    presets: () => options.presets ?? [entrance],
                    selectedPlanId: 'plan-1',
                    initialSearch: search,
                    surface: options.surface,
                });

                return () => h('div');
            },
        }),
    );

    return { state, wrapper };
}

beforeEach(() => {
    localStorage.clear();
    consent('unset');
    window.history.replaceState({}, '', '/admin/events/event-1/seating/plan');
});

afterEach(() => {
    vi.useRealTimers();
    consent('unset');
});

describe('reading the URL it arrived with', () => {
    it('opens on the plan, the turn and the view the link names', () => {
        const { state } = mountState(
            'plan=plan-2&turns=2&x=100&y=200&zoom=1.5',
        );

        expect(state.planId.value).toBe('plan-2');
        expect(state.orientation.value.quarterTurns).toBe(2);
        expect(state.sceneView.value).toEqual({
            panX: 100,
            panY: 200,
            zoom: 1.5,
        });
        expect(state.viewpoint.value).toBeNull();
    });

    it("falls back to the server's plan for a plan that is not the event's", () => {
        expect(mountState('plan=elsewhere').state.planId.value).toBe('plan-1');
        expect(mountState('').state.planId.value).toBe('plan-1');
    });

    it('stands at the station a link names, turned so it looks up', () => {
        const { state } = mountState('station=st1');

        expect(state.viewpoint.value).toEqual({ kind: 'station', id: 'st1' });
        expect(state.orientation.value.quarterTurns).toBe(2);
        expect(state.viewpointStation.value?.name).toBe('Stage');
    });

    it('opens a saved view a link names', () => {
        const { state } = mountState('preset=pr1');

        expect(state.viewpoint.value).toEqual({ kind: 'preset', id: 'pr1' });
        expect(state.orientation.value.quarterTurns).toBe(1);
        expect(state.sceneView.value).toEqual({
            panX: 3000,
            panY: 2000,
            zoom: 2,
        });
    });

    it("keeps the label while the numbers are the viewpoint's and drops it when they are not", () => {
        expect(
            mountState('preset=pr1&turns=1&x=3000&y=2000&zoom=2').state
                .viewpoint.value,
        ).toEqual({ kind: 'preset', id: 'pr1' });
        expect(
            mountState('preset=pr1&turns=1&x=3500&y=2000&zoom=2').state
                .viewpoint.value,
        ).toBeNull();
        expect(
            mountState('station=st1&turns=3').state.viewpoint.value,
        ).toBeNull();
    });

    it('still opens the view of a link whose saved view was deleted', () => {
        const { state } = mountState(
            'preset=pr1&turns=1&x=3000&y=2000&zoom=2',
            {
                presets: [],
            },
        );

        expect(state.viewpoint.value).toBeNull();
        expect(state.orientation.value.quarterTurns).toBe(1);
        expect(state.sceneView.value?.zoom).toBe(2);
    });

    it("ignores a label of another plan's viewpoint", () => {
        const { state } = mountState('plan=plan-2&station=st1');

        expect(state.viewpoint.value).toBeNull();
        expect(state.orientation.value.quarterTurns).toBe(0);
    });
});

describe('choosing', () => {
    it("stands at a station, and back at the plan's orientation", () => {
        const { state } = mountState('');

        state.chooseViewpoint({ kind: 'station', id: 'st1' });

        expect(state.orientation.value.quarterTurns).toBe(2);
        expect(state.isDefault.value).toBe(false);

        state.chooseViewpoint(null);

        expect(state.orientation.value.quarterTurns).toBe(0);
        expect(state.sceneView.value).toBeNull();
        expect(state.viewpoint.value).toBeNull();
        expect(state.isDefault.value).toBe(true);
    });

    it('keeps the viewpoint while the scene settles on the default view, and drops it on a turn by hand', async () => {
        const { state } = mountState('');

        state.chooseViewpoint({ kind: 'station', id: 'st1' });
        // The scene reports the default view as null.
        state.sceneView.value = null;
        await nextTick();

        expect(state.viewpoint.value).toEqual({ kind: 'station', id: 'st1' });

        state.orientation.value = { quarterTurns: 1 };
        await nextTick();

        expect(state.viewpoint.value).toBeNull();
    });

    it('drops the viewpoint when the view is panned away from it', async () => {
        const { state } = mountState('preset=pr1');

        state.sceneView.value = { panX: 100, panY: 100, zoom: 2 };
        await nextTick();

        expect(state.viewpoint.value).toBeNull();
        expect(state.orientation.value.quarterTurns).toBe(1);
    });

    it('drops the viewpoint when its saved view is deleted', async () => {
        const presets = ref<Preset[]>([entrance]);
        let state!: PlanViewState;
        mount(
            defineComponent({
                setup() {
                    state = usePlanViewState({
                        eventId: 'event-1',
                        plans: () => plans,
                        stations: () => [],
                        presets: () => presets.value,
                        selectedPlanId: 'plan-1',
                        initialSearch: 'preset=pr1',
                    });

                    return () => h('div');
                },
            }),
        );

        expect(state.viewpoint.value).not.toBeNull();

        presets.value = [];
        await nextTick();

        expect(state.viewpoint.value).toBeNull();
        // The view stays as it was; only the label goes.
        expect(state.orientation.value.quarterTurns).toBe(1);
    });

    it('fits the next plan whole and keeps the turn, but not the viewpoint', () => {
        const { state } = mountState('station=st1');

        state.choosePlan('plan-2');

        expect(state.planId.value).toBe('plan-2');
        expect(state.orientation.value.quarterTurns).toBe(2);
        expect(state.sceneView.value).toBeNull();
        expect(state.viewpoint.value).toBeNull();
    });
});

describe('the address bar and the device', () => {
    it('writes the plan into a bare URL once mounted', () => {
        mountState('');

        expect(window.location.search).toBe('?plan=plan-1');
    });

    it('rewrites the URL a quarter second after the last change, keeping other parameters', async () => {
        window.history.replaceState(
            {},
            '',
            '/admin/events/event-1/seating/plan?utm=beamer',
        );
        vi.useFakeTimers();
        const { state } = mountState('utm=beamer');

        state.chooseViewpoint({ kind: 'station', id: 'st1' });
        await nextTick();

        // Not yet: the change is still settling.
        expect(window.location.search).toBe('?utm=beamer&plan=plan-1');

        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(window.location.search).toBe(
            '?utm=beamer&plan=plan-1&station=st1&turns=2',
        );
    });

    it('remembers the view per event on the device, with functional storage allowed', async () => {
        vi.useFakeTimers();
        const { state } = mountState('');

        state.chooseViewpoint({ kind: 'preset', id: 'pr1' });
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(localStorage.getItem(memoryKey('event-1'))).toBe(
            'plan=plan-1&preset=pr1&turns=1&x=3000&y=2000&zoom=2',
        );
    });

    it('remembers nothing and clears what was there when functional storage is refused', async () => {
        consent('no');
        localStorage.setItem(memoryKey('event-1'), 'plan=plan-2');
        vi.useFakeTimers();
        const { state } = mountState('');

        state.chooseViewpoint({ kind: 'preset', id: 'pr1' });
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(localStorage.getItem(memoryKey('event-1'))).toBeNull();
    });

    it('stops writing once the page is gone', async () => {
        vi.useFakeTimers();
        const { state, wrapper } = mountState('');

        state.chooseViewpoint({ kind: 'station', id: 'st1' });
        await nextTick();
        wrapper.unmount();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS * 2);

        expect(window.location.search).toBe('?plan=plan-1');
    });
});

describe('restoring the last view of the event on this device', () => {
    it('restores it after mount when the URL names nothing', () => {
        localStorage.setItem(
            memoryKey('event-1'),
            'plan=plan-2&turns=3&x=500&y=600&zoom=2',
        );

        const { state } = mountState('');

        expect(state.planId.value).toBe('plan-2');
        expect(state.orientation.value.quarterTurns).toBe(3);
        expect(state.sceneView.value).toEqual({
            panX: 500,
            panY: 600,
            zoom: 2,
        });
        expect(window.location.search).toBe(
            '?plan=plan-2&turns=3&x=500&y=600&zoom=2',
        );
    });

    it('does not restore it over a URL that names a plan or a view', () => {
        localStorage.setItem(memoryKey('event-1'), 'plan=plan-2&turns=3');

        expect(
            mountState('plan=plan-1').state.orientation.value.quarterTurns,
        ).toBe(0);
        expect(mountState('turns=1').state.planId.value).toBe('plan-1');
    });

    it('does not restore it when functional storage is refused', () => {
        consent('no');
        localStorage.setItem(memoryKey('event-1'), 'plan=plan-2&turns=3');

        expect(mountState('').state.planId.value).toBe('plan-1');
    });

    it('does not restore a plan the event no longer has', () => {
        localStorage.setItem(memoryKey('event-1'), 'plan=gone&turns=3');

        const { state } = mountState('');

        expect(state.planId.value).toBe('plan-1');
        expect(state.orientation.value.quarterTurns).toBe(0);
    });

    it('reads the device only after mount, never during setup (the server render has no storage)', () => {
        const get = vi.spyOn(Storage.prototype, 'getItem');
        let readDuringSetup = false;

        mount(
            defineComponent({
                setup() {
                    usePlanViewState({
                        eventId: 'event-1',
                        plans: () => plans,
                        stations: () => [],
                        presets: () => [],
                        selectedPlanId: 'plan-1',
                        initialSearch: '',
                    });
                    readDuringSetup = get.mock.calls.length > 0;

                    return () => h('div');
                },
            }),
        );

        expect(readDuringSetup).toBe(false);
        expect(get).toHaveBeenCalled();
    });
});

describe('an embedding (F3c: the seat assignment, the check-in desks)', () => {
    it('never writes the address bar of the page that hosts it', async () => {
        window.history.replaceState(
            {},
            '',
            '/admin/events/event-1/entrance?search=anna',
        );
        vi.useFakeTimers();
        const { state } = mountState('', { surface: 'admission-desk' });

        state.chooseViewpoint({ kind: 'station', id: 'st1' });
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(window.location.search).toBe('?search=anna');
    });

    it("remembers its view under a key of its own and leaves the page's alone", async () => {
        localStorage.setItem(memoryKey('event-1'), 'plan=plan-2&turns=3');
        vi.useFakeTimers();
        const { state } = mountState('', { surface: 'assign' });

        // It did not take the page's view either: that one is the organiser's.
        expect(state.planId.value).toBe('plan-1');

        state.chooseViewpoint({ kind: 'preset', id: 'pr1' });
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(localStorage.getItem(memoryKey('event-1', 'assign'))).toBe(
            'plan=plan-1&preset=pr1&turns=1&x=3000&y=2000&zoom=2',
        );
        expect(localStorage.getItem(memoryKey('event-1'))).toBe(
            'plan=plan-2&turns=3',
        );
    });

    it('restores the last view of its own surface after mount', () => {
        localStorage.setItem(
            memoryKey('event-1', 'admission-desk'),
            'plan=plan-2&turns=2',
        );
        localStorage.setItem(
            memoryKey('event-1', 'competition-desk'),
            'plan=plan-1&turns=1',
        );

        const { state } = mountState('', { surface: 'admission-desk' });

        expect(state.planId.value).toBe('plan-2');
        expect(state.orientation.value.quarterTurns).toBe(2);
    });

    it('forgets what was kept when functional storage is refused', async () => {
        consent('no');
        localStorage.setItem(memoryKey('event-1', 'assign'), 'plan=plan-2');
        vi.useFakeTimers();
        const { state } = mountState('', { surface: 'assign' });

        state.chooseViewpoint({ kind: 'station', id: 'st1' });
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(localStorage.getItem(memoryKey('event-1', 'assign'))).toBeNull();
    });
});

describe('the seat overlay (F3d, D-RES-05)', () => {
    it('opens on the overlay a link names, and on none without one', () => {
        expect(mountState('plan=plan-1&overlay=team').state.overlay.value).toBe(
            'team',
        );
        expect(mountState('plan=plan-1').state.overlay.value).toBe('none');
        expect(mountState('overlay=bogus').state.overlay.value).toBe('none');
    });

    it('keeps it in the address bar and on the device with the rest of the view', async () => {
        vi.useFakeTimers();
        const { state } = mountState('');

        state.chooseViewpoint({ kind: 'station', id: 'st1' });
        state.chooseOverlay('status');
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(window.location.search).toBe(
            '?plan=plan-1&station=st1&turns=2&overlay=status',
        );
        expect(localStorage.getItem(memoryKey('event-1'))).toBe(
            'plan=plan-1&station=st1&turns=2&overlay=status',
        );
        expect(state.search.value).toContain('overlay=status');

        // Nothing is the absence of the key.
        state.chooseOverlay('none');
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(window.location.search).toBe('?plan=plan-1&station=st1&turns=2');
    });

    it('survives a viewpoint, a turn and another plan, and keeps a viewpoint standing', async () => {
        const { state } = mountState('');

        state.chooseOverlay('name');
        state.chooseViewpoint({ kind: 'preset', id: 'pr1' });
        await nextTick();

        expect(state.overlay.value).toBe('name');
        expect(state.viewpoint.value).toEqual({ kind: 'preset', id: 'pr1' });

        state.chooseViewpoint(null);
        state.choosePlan('plan-2');
        await nextTick();

        expect(state.overlay.value).toBe('name');
        // An overlay alone is no turned or moved view.
        expect(state.isDefault.value).toBe(true);
    });

    it("restores the device's overlay with its view, and lets a link's overlay win", () => {
        localStorage.setItem(
            memoryKey('event-1'),
            'plan=plan-2&turns=1&overlay=team',
        );

        expect(mountState('').state.overlay.value).toBe('team');

        const linked = mountState('overlay=status').state;

        expect(linked.overlay.value).toBe('status');
        expect(linked.planId.value).toBe('plan-1');
        expect(linked.orientation.value.quarterTurns).toBe(0);
    });

    it("remembers an embedding's overlay under its own key", async () => {
        vi.useFakeTimers();
        const { state } = mountState('', { surface: 'assign' });

        state.chooseOverlay('team');
        await nextTick();
        vi.advanceTimersByTime(VIEW_SYNC_DELAY_MS);

        expect(localStorage.getItem(memoryKey('event-1', 'assign'))).toBe(
            'plan=plan-1&overlay=team',
        );
        expect(localStorage.getItem(memoryKey('event-1'))).toBeNull();
    });
});
