// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PlanViewpointSelect from './PlanViewpointSelect.vue';

/**
 * D-RES-03: where the organiser stands — the plan's own orientation, every
 * station, every saved view — as one native select that reports a choice and
 * reads "Own view" for a view that was turned or moved by hand.
 */
type Station = Konventix.Resources.Data.StationData;
type Preset = Konventix.Resources.Data.PlanViewPresetData;

const stage: Station = {
    id: 'st1',
    planId: 'plan-1',
    name: 'Stage',
    type: 'infopoint',
    xMm: 0,
    yMm: 0,
    headingDegrees: 180,
    active: true,
};
const entrance: Preset = {
    id: 'pr1',
    planId: 'plan-1',
    name: 'Entrance',
    quarterTurns: 1,
    panX: 0,
    panY: 0,
    zoom: 1,
    stationId: null,
    mine: true,
};

function mountSelect(props: Record<string, unknown> = {}) {
    return mount(PlanViewpointSelect, {
        props: {
            stations: [stage],
            presets: [entrance],
            viewpoint: null,
            isDefault: true,
            ...props,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

function options(wrapper: ReturnType<typeof mountSelect>) {
    return wrapper
        .findAll('option')
        .map((o) => `${o.attributes('value')}|${o.text()}`);
}

describe('PlanViewpointSelect', () => {
    it("lists the plan's orientation, its stations and its saved views", () => {
        expect(options(mountSelect())).toEqual([
            '|Plan orientation',
            'station:st1|Stage (Infopoint)',
            'preset:pr1|Entrance',
        ]);
        expect(
            mountSelect()
                .findAll('optgroup')
                .map((g) => g.attributes('label')),
        ).toEqual(['Stations', 'Saved views']);
    });

    it('leaves out a group that has nothing in it', () => {
        expect(options(mountSelect({ stations: [], presets: [] }))).toEqual([
            '|Plan orientation',
        ]);
    });

    it('selects the viewpoint it was given', () => {
        const wrapper = mountSelect({
            viewpoint: { kind: 'station', id: 'st1' },
            isDefault: false,
        });

        expect((wrapper.get('select').element as HTMLSelectElement).value).toBe(
            'station:st1',
        );
    });

    it('reads "Own view" for a view turned or moved by hand, and not for the default', () => {
        const own = mountSelect({ isDefault: false });

        expect(options(own)).toContain('custom|Own view');
        expect((own.get('select').element as HTMLSelectElement).value).toBe(
            'custom',
        );
        expect(options(mountSelect())).not.toContain('custom|Own view');
    });

    it('reports a station, a saved view and the way back to the plan', async () => {
        const wrapper = mountSelect({
            viewpoint: { kind: 'station', id: 'st1' },
            isDefault: false,
        });
        const select = wrapper.get('select');

        await select.setValue('preset:pr1');
        await select.setValue('');
        await select.setValue('station:st1');

        expect(wrapper.emitted('choose')).toEqual([
            [{ kind: 'preset', id: 'pr1' }],
            [null],
            [{ kind: 'station', id: 'st1' }],
        ]);
    });

    it('does not report the "Own view" state as a choice', async () => {
        const wrapper = mountSelect({ isDefault: false });

        await wrapper.get('select').setValue('custom');

        expect(wrapper.emitted('choose')).toBeUndefined();
    });
});
