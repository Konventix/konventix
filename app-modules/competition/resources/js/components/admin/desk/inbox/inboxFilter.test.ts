import { describe, expect, it } from 'vitest';
import {
    filterRooms,
    isPingFor,
    sideNameMap,
    waitingCount,
} from './inboxFilter';
import type { InboxRoom } from './inboxFilter';

function room(overrides: Partial<InboxRoom>): InboxRoom {
    return {
        kind: 'match',
        subjectId: 'm1',
        roomId: 'r1',
        bracket: null,
        round: 1,
        position: 1,
        state: 'scheduled',
        sideNames: ['Alpha', 'Bravo'],
        lastLineAt: null,
        preview: null,
        unread: 0,
        lastAuthorRole: null,
        waitingForDesk: false,
        serverResult: null,
        ...overrides,
    };
}

describe('desk inbox filters (spec A7.2)', () => {
    const rooms = [
        room({
            kind: 'competition',
            subjectId: 'c1',
            roomId: 'rc',
            state: 'running',
            unread: 2,
        }),
        room({
            subjectId: 'm1',
            roomId: 'r1',
            state: 'live',
            waitingForDesk: true,
        }),
        room({ subjectId: 'm2', roomId: 'r2', state: 'scheduled', unread: 1 }),
        room({ subjectId: 'm3', roomId: 'r3', state: 'finished' }),
        room({
            subjectId: 'm4',
            roomId: null,
            state: 'live',
            serverResult: {
                matchId: 'm4',
                reportId: 'rep4',
                bracket: null,
                round: 1,
                position: 4,
                scores: [2, 1],
                reportedAt: '2026-11-21T19:00:00+00:00',
                escalatedAt: '2026-11-21T19:10:00+00:00',
                stageName: null,
                sides: [],
                disputed: false,
                winnerName: null,
            },
        }),
    ];

    it('keeps every room for "all", in the server order', () => {
        expect(filterRooms(rooms, 'all').map((each) => each.subjectId)).toEqual(
            ['c1', 'm1', 'm2', 'm3', 'm4'],
        );
    });

    it('keeps live matches for "live"', () => {
        expect(
            filterRooms(rooms, 'live').map((each) => each.subjectId),
        ).toEqual(['m1', 'm4']);
    });

    it('keeps rooms waiting for the desk — a side line or a server result — for "waiting"', () => {
        expect(
            filterRooms(rooms, 'waiting').map((each) => each.subjectId),
        ).toEqual(['m1', 'm4']);
        expect(waitingCount(rooms)).toBe(2);
    });

    it('keeps rooms with unread lines for "unread"', () => {
        expect(
            filterRooms(rooms, 'unread').map((each) => each.subjectId),
        ).toEqual(['c1', 'm2']);
    });

    it('matches a ping to its row by room, or by subject before the room exists', () => {
        expect(
            isPingFor(rooms[1], {
                roomId: 'r1',
                kind: 'match',
                subjectId: 'm1',
                at: 'x',
            }),
        ).toBe(true);
        expect(
            isPingFor(rooms[4], {
                roomId: 'r9',
                kind: 'match',
                subjectId: 'm4',
                at: 'x',
            }),
        ).toBe(true);
        expect(
            isPingFor(rooms[2], {
                roomId: 'r1',
                kind: 'match',
                subjectId: 'm1',
                at: 'x',
            }),
        ).toBe(false);
    });

    it('keys side names by slot position from 1, as the room wall reads them', () => {
        expect(sideNameMap(rooms[1])).toEqual({ '1': 'Alpha', '2': 'Bravo' });
        expect(
            sideNameMap(room({ kind: 'competition', sideNames: [] })),
        ).toEqual({});
    });
});
