import { describe, expect, it } from 'vitest';
import { finishingOrder, lobbyLetter, lobbyTables } from './grandPrix';

type Side = Konventix.Competition.Data.BracketSideData;
type Standing = Konventix.Competition.Data.DeskStandingData;

function side(position: number, score: number | null): Side {
    return {
        position,
        entrantId: `e${position}`,
        teamId: `t${position}`,
        teamName: `Driver ${position}`,
        score,
        winner: false,
        awaiting: false,
    };
}

function standing(
    id: string,
    group: string,
    placement: number,
    points: number,
): Standing {
    return {
        entrantId: id,
        teamName: id,
        group,
        placement,
        wins: 0,
        losses: 0,
        draws: 0,
        points,
        tiebreaker: 0,
        advance: null,
        score: null,
        joinedRound: null,
    };
}

describe('lobbyLetter', () => {
    it('counts A to Z and on to AA', () => {
        expect([1, 2, 26, 27, 28].map(lobbyLetter)).toEqual([
            'A',
            'B',
            'Z',
            'AA',
            'AB',
        ]);
    });
});

describe('finishingOrder', () => {
    const table = {
        resultUnit: 'placement' as const,
        pointsTable: [10, 6, 3],
    };

    it('sorts placements ascending and prices them from the table', () => {
        const rows = finishingOrder(
            [side(1, 3), side(2, 1), side(3, 2), side(4, null)],
            table,
        );

        expect(rows.map((row) => row.teamName)).toEqual([
            'Driver 2',
            'Driver 3',
            'Driver 1',
            'Driver 4',
        ]);
        expect(rows.map((row) => row.points)).toEqual([10, 6, 3, null]);
    });

    it('sorts cup points descending and shares a level place', () => {
        const rows = finishingOrder([side(1, 40), side(2, 52), side(3, 52)], {
            resultUnit: 'cup_points',
            pointsTable: [],
        });

        expect(rows.map((row) => row.place)).toEqual([1, 1, 3]);
        expect(rows.map((row) => row.points)).toEqual([52, 52, 40]);
    });
});

describe('lobbyTables', () => {
    it('ranks inside the lobby and lets level drivers share the place', () => {
        const tables = lobbyTables([
            standing('b1', 'B', 2, 9),
            standing('a1', 'A', 1, 12),
            standing('a2', 'A', 3, 7),
            standing('a3', 'A', 3, 7),
        ]);

        expect(tables.map((table) => table.lobby)).toEqual(['A', 'B']);
        expect(tables[0].rows.map((row) => row.lobbyPlace)).toEqual([1, 2, 2]);
    });
});
