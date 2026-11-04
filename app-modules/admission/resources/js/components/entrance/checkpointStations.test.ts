import { describe, expect, it } from 'vitest';
import { stationChoices, stationGone } from './checkpointStations';

type Row = Konventix.Admission.Data.CheckpointRowData;
type Station = Konventix.Admission.Data.StationData;

function station(overrides: Partial<Station> = {}): Station {
    return {
        id: 's1',
        name: 'Einlass Nord',
        type: 'checkin',
        typeLabel: 'Check-in',
        onPlan: true,
        ...overrides,
    };
}

function row(overrides: Partial<Row> = {}): Row {
    return {
        id: 'c1',
        name: 'North gate',
        deviceCount: 0,
        checkInCount: 0,
        deletable: true,
        handsOverPickups: false,
        stationId: null,
        station: null,
        pickupHint: null,
        lanes: [],
        ...overrides,
    };
}

describe('stationGone', () => {
    it('is false for a door without a station and for one whose station is on the plan', () => {
        expect(stationGone(row())).toBe(false);
        expect(stationGone(row({ stationId: 's1', station: station() }))).toBe(
            false,
        );
    });

    it('is true once the bound station left the plan, or was never heard of', () => {
        expect(
            stationGone(
                row({ stationId: 's1', station: station({ onPlan: false }) }),
            ),
        ).toBe(true);
        expect(stationGone(row({ stationId: 's1', station: null }))).toBe(true);
    });
});

describe('stationChoices', () => {
    const onPlan = [station({ id: 'a' }), station({ id: 'b' })];

    it('offers the stations on the plan', () => {
        expect(stationChoices(onPlan, null)).toEqual(onPlan);
        expect(stationChoices(onPlan, station({ id: 'b' }))).toEqual(onPlan);
    });

    it("keeps the door's own station that left the plan as one more choice", () => {
        const gone = station({ id: 'gone', onPlan: false });

        expect(stationChoices(onPlan, gone)).toEqual([...onPlan, gone]);
    });
});
