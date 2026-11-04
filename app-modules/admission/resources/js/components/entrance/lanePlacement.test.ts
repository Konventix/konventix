import { describe, expect, it, vi } from 'vitest';
import {
    lanePayload,
    lanesOf,
    NO_LANE,
    placementOptions,
    placementPayload,
    placementValue,
    WHOLE_EVENT,
} from './lanePlacement';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

const checkpoints = [
    { id: 'c1', name: 'North gate' },
    { id: 'c2', name: 'South gate' },
];
const lanes = [
    { id: 'l1', name: 'Lane 1', checkpointId: 'c1' },
    { id: 'l2', name: 'Lane 2', checkpointId: 'c1' },
    { id: 'l3', name: 'Lane A', checkpointId: 'c2' },
];

describe('lanesOf', () => {
    it('offers only the lanes of the checkpoint', () => {
        expect(lanesOf(lanes, 'c1').map((lane) => lane.id)).toEqual([
            'l1',
            'l2',
        ]);
        expect(lanesOf(lanes, null)).toEqual([]);
    });
});

describe('placementOptions', () => {
    it('lists the event, each door and each of its lanes', () => {
        expect(
            placementOptions(checkpoints, lanes).map((o) => [o.value, o.label]),
        ).toEqual([
            [WHOLE_EVENT, 'Whole event'],
            ['checkpoint:c1', 'North gate (all lanes)'],
            ['lane:l1', 'North gate → Lane 1'],
            ['lane:l2', 'North gate → Lane 2'],
            ['checkpoint:c2', 'South gate (all lanes)'],
            ['lane:l3', 'South gate → Lane A'],
        ]);
    });
});

describe('placement values', () => {
    it('round-trips every kind of assignment', () => {
        const kinds = [
            { checkpointId: null, laneId: null },
            { checkpointId: 'c1', laneId: null },
            { checkpointId: null, laneId: 'l1' },
        ];

        for (const kind of kinds) {
            expect(placementPayload(placementValue(kind))).toEqual(kind);
        }
    });

    it('lets a lane win over its checkpoint, which the server fills in', () => {
        expect(placementValue({ checkpointId: 'c1', laneId: 'l1' })).toBe(
            'lane:l1',
        );
    });
});

describe('lanePayload', () => {
    it('turns the sentinel into null', () => {
        expect(lanePayload(NO_LANE)).toBeNull();
        expect(lanePayload('l1')).toBe('l1');
    });
});
