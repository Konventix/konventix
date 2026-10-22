import { describe, expect, it } from 'vitest';
import type { PresenceDelta, PresenceLists } from './presence';
import { applyDelta, sortPeople, visibleHub } from './presence';

type Person = Konventix.Community.Data.ShoutboxPresenceData;

const person = (
    ref: string,
    username: string,
    status: 'online' | 'away' = 'online',
): Person => ({
    ref,
    username,
    status,
    checkedIn: false,
    displayName: undefined,
});

const delta = (
    change: PresenceDelta['change'],
    group: PresenceDelta['group'],
    who: Person,
): PresenceDelta => ({
    roomId: 'room-1',
    change,
    group,
    ref: who.ref,
    person: change === 'left' ? null : who,
});

const empty: PresenceLists = { presence: [], hub: [] };

describe('sortPeople', () => {
    it('lists online before away, then by handle', () => {
        const sorted = sortPeople([
            person('c', 'cara', 'away'),
            person('b', 'bob'),
            person('a', 'ada'),
        ]);

        expect(sorted.map((entry) => entry.ref)).toEqual(['a', 'b', 'c']);
    });
});

describe('applyDelta', () => {
    it('adds a person who joined the room', () => {
        const next = applyDelta(
            empty,
            delta('joined', 'room', person('a', 'ada')),
        );

        expect(next.presence.map((entry) => entry.ref)).toEqual(['a']);
    });

    it('keeps the raw hub entry when somebody opens the room, and shows them once', () => {
        const ada = person('a', 'ada');
        const next = applyDelta(
            { presence: [], hub: [ada] },
            delta('joined', 'room', ada),
        );

        expect(next.presence).toHaveLength(1);
        expect(next.hub).toEqual([ada]);
        expect(visibleHub(next)).toEqual([]);
    });

    it('does not show somebody on the hub who is already in the room', () => {
        const ada = person('a', 'ada');
        const next = applyDelta(
            { presence: [ada], hub: [] },
            delta('joined', 'hub', ada),
        );

        expect(next.presence).toHaveLength(1);
        expect(visibleHub(next)).toEqual([]);
    });

    it('shows a person on the hub again when they leave the room after a dropped hub join', () => {
        const ada = person('a', 'ada');
        const bob = person('b', 'bob');

        // The hub join of Ada was dropped by the socket: the beat's answer
        // listed her on the hub, she opened the room, then left it.
        let lists: PresenceLists = { presence: [], hub: [ada, bob] };

        lists = applyDelta(lists, delta('joined', 'room', ada));

        expect(visibleHub(lists)).toEqual([bob]);

        lists = applyDelta(lists, delta('left', 'room', ada));

        expect(visibleHub(lists)).toEqual([ada, bob]);
    });

    it('replaces a row on a status change instead of duplicating it', () => {
        const next = applyDelta(
            { presence: [person('a', 'ada')], hub: [] },
            delta('status', 'room', person('a', 'ada', 'away')),
        );

        expect(next.presence).toHaveLength(1);
        expect(next.presence[0]?.status).toBe('away');
    });

    it('removes a person from the group they left, and only that group', () => {
        const ada = person('a', 'ada');
        const next = applyDelta(
            { presence: [ada], hub: [ada] },
            delta('left', 'hub', ada),
        );

        expect(next.hub).toEqual([]);
        expect(next.presence).toHaveLength(1);
    });
});
