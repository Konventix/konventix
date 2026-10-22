import { describe, expect, it } from 'vitest';
import type { PlanViewParams } from './planViewParams';
import {
    EMPTY_PLAN_VIEW_PARAMS,
    isEmptyPlanViewParams,
    mergePlanViewSearch,
    namesAView,
    parsePlanViewParams,
    planViewSearch,
} from './planViewParams';

/**
 * D-RES-04: the view is in the URL — shareable, a beamer link — and the
 * device remembers the same string. One parser guards both, so a malformed
 * link degrades to the default view instead of breaking the page.
 */
const plan = '01JABCDEFGHJKMNPQRSTVWXYZ0';
const preset = '01JPRESET0000000000000000A';

describe('the URL round trip', () => {
    it.each<[string, PlanViewParams]>([
        ['nothing', EMPTY_PLAN_VIEW_PARAMS],
        ['a plan', { ...EMPTY_PLAN_VIEW_PARAMS, planId: plan }],
        [
            'a turn on the default view',
            { ...EMPTY_PLAN_VIEW_PARAMS, planId: plan, quarterTurns: 2 },
        ],
        [
            'a turn, a pan and a zoom',
            {
                ...EMPTY_PLAN_VIEW_PARAMS,
                planId: plan,
                quarterTurns: 3,
                view: { panX: 20000, panY: -1500, zoom: 1.25 },
            },
        ],
        [
            'a saved view and its numbers',
            {
                planId: plan,
                presetId: preset,
                stationId: null,
                quarterTurns: 2,
                view: { panX: 100, panY: 200, zoom: 2 },
                overlay: null,
            },
        ],
        [
            'a station and its numbers',
            {
                planId: plan,
                presetId: null,
                stationId: preset,
                quarterTurns: 0,
                view: { panX: 5500, panY: 3000, zoom: 0.8 },
                overlay: null,
            },
        ],
    ])('keeps %s', (_name, params) => {
        expect(parsePlanViewParams(planViewSearch(params))).toEqual(params);
    });

    it('writes a fixed order and rounds the pan to millimetres and the zoom to three decimals', () => {
        expect(
            planViewSearch({
                planId: plan,
                presetId: null,
                stationId: null,
                quarterTurns: 1,
                view: { panX: 100.4, panY: 200.6, zoom: 1.23456 },
                overlay: null,
            }),
        ).toBe(`plan=${plan}&turns=1&x=100&y=201&zoom=1.235`);
    });

    it('accepts a query string with its question mark', () => {
        expect(parsePlanViewParams(`?plan=${plan}&turns=2`)).toEqual({
            ...EMPTY_PLAN_VIEW_PARAMS,
            planId: plan,
            quarterTurns: 2,
        });
    });
});

describe('what comes from the outside', () => {
    it.each([
        ['a fifth quarter turn', 'turns=4'],
        ['a negative quarter turn', 'turns=-1'],
        ['a fractional quarter turn', 'turns=1.5'],
        ['a turn that is no number', 'turns=left'],
    ])('drops %s', (_name, search) => {
        expect(parsePlanViewParams(search).quarterTurns).toBeNull();
    });

    it('takes a pan and a zoom only together', () => {
        expect(parsePlanViewParams('x=100&y=200').view).toBeNull();
        expect(parsePlanViewParams('x=100&zoom=2').view).toBeNull();
        expect(parsePlanViewParams('x=100&y=200&zoom=2').view).toEqual({
            panX: 100,
            panY: 200,
            zoom: 2,
        });
    });

    it("holds a zoom to the scene's limits and drops a pan far outside any plan", () => {
        expect(parsePlanViewParams('x=0&y=0&zoom=500').view?.zoom).toBe(8);
        expect(parsePlanViewParams('x=0&y=0&zoom=0.001').view?.zoom).toBe(0.05);
        expect(parsePlanViewParams('x=999999999&y=0&zoom=1').view).toBeNull();
    });

    it.each([
        'x=abc&y=1&zoom=1',
        'x=1&y=1&zoom=-2e3',
        'x=1&y=1&zoom=NaN',
        'x=1&y=1&zoom=',
    ])('drops %s', (search) => {
        expect(parsePlanViewParams(search).view).toBeNull();
    });

    it('drops an identifier that is not id-shaped', () => {
        expect(parsePlanViewParams('plan=../../etc').planId).toBeNull();
        expect(parsePlanViewParams('plan=' + 'A'.repeat(41)).planId).toBeNull();
        expect(parsePlanViewParams('preset=%3Cscript%3E').presetId).toBeNull();
        expect(parsePlanViewParams('station=').stationId).toBeNull();
    });
});

describe('namesAView / isEmptyPlanViewParams', () => {
    it('tells a bare plan from a view', () => {
        const bare = { ...EMPTY_PLAN_VIEW_PARAMS, planId: plan };

        expect(namesAView(bare)).toBe(false);
        expect(isEmptyPlanViewParams(bare)).toBe(false);
        expect(isEmptyPlanViewParams(EMPTY_PLAN_VIEW_PARAMS)).toBe(true);
        expect(namesAView({ ...bare, quarterTurns: 0 })).toBe(true);
        expect(namesAView({ ...bare, presetId: preset })).toBe(true);
        expect(namesAView({ ...bare, stationId: preset })).toBe(true);
        expect(
            namesAView({ ...bare, view: { panX: 0, panY: 0, zoom: 1 } }),
        ).toBe(true);
        // F3d: a link that asks for the seats' teams is a view of its own.
        expect(namesAView({ ...bare, overlay: 'team' })).toBe(true);
    });
});

describe('the seat overlay (F3d, D-RES-05)', () => {
    it.each(['name', 'team', 'status'] as const)(
        'keeps the %s overlay, last in the query',
        (overlay) => {
            const params = {
                ...EMPTY_PLAN_VIEW_PARAMS,
                planId: plan,
                quarterTurns: 1 as const,
                overlay,
            };

            expect(planViewSearch(params)).toBe(
                `plan=${plan}&turns=1&overlay=${overlay}`,
            );
            expect(parsePlanViewParams(planViewSearch(params))).toEqual(params);
        },
    );

    it.each(['none', 'NAME', 'names', '', '%3Cscript%3E'])(
        'drops the overlay %s: nothing is the absence of the key',
        (value) => {
            expect(parsePlanViewParams(`overlay=${value}`).overlay).toBeNull();
        },
    );

    it('is one of its own parameters for the merge', () => {
        expect(
            mergePlanViewSearch('utm=beamer&overlay=team', {
                ...EMPTY_PLAN_VIEW_PARAMS,
                overlay: 'status',
            }),
        ).toBe('utm=beamer&overlay=status');
        expect(
            mergePlanViewSearch(
                'utm=beamer&overlay=team',
                EMPTY_PLAN_VIEW_PARAMS,
            ),
        ).toBe('utm=beamer');
    });
});

describe('mergePlanViewSearch', () => {
    it('replaces its own parameters and keeps everything else', () => {
        expect(
            mergePlanViewSearch(
                `utm=beamer&plan=other&turns=1&x=1&y=2&zoom=3&station=${preset}`,
                {
                    ...EMPTY_PLAN_VIEW_PARAMS,
                    planId: plan,
                    quarterTurns: 2,
                },
            ),
        ).toBe(`utm=beamer&plan=${plan}&turns=2`);
    });

    it('leaves nothing behind when there is nothing to say', () => {
        expect(
            mergePlanViewSearch('plan=a&turns=1', EMPTY_PLAN_VIEW_PARAMS),
        ).toBe('');
    });
});
