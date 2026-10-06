import { describe, expect, it } from 'vitest';
import type { PresenceDelta, PresenceLists } from './presence';
import { applyDelta, sortPeople } from './presence';

type Person = Konventix.Community.Data.ShoutboxPresenceData;

const person = (
    ref: string,
    displayName: string,
    status: 'online' | 'away' = 'online',
): Person => ({ ref, displayName, status, checkedIn: false });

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
    it('lists online before away, then by name', () => {
        const sorted = sortPeople([
            person('c', 'Cara', 'away'),
            person('b', 'Bob'),
            person('a', 'Ada'),
        ]);

        expect(sorted.map((entry) => entry.ref)).toEqual(['a', 'b', 'c']);
    });
});

describe('applyDelta', () => {
    it('adds a person who joined the room', () => {
        const next = applyDelta(
            empty,
            delta('joined', 'room', person('a', 'Ada')),
        );

        expect(next.presence.map((entry) => entry.ref)).toEqual(['a']);
    });

    it('moves a hub visitor into the room when they open it', () => {
        const ada = person('a', 'Ada');
        const next = applyDelta(
            { presence: [], hub: [ada] },
            delta('joined', 'room', ada),
        );

        expect(next.presence).toHaveLength(1);
        expect(next.hub).toEqual([]);
    });

    it('does not list somebody on the hub who is already in the room', () => {
        const ada = person('a', 'Ada');
        const next = applyDelta(
            { presence: [ada], hub: [] },
            delta('joined', 'hub', ada),
        );

        expect(next.hub).toEqual([]);
        expect(next.presence).toHaveLength(1);
    });

    it('replaces a row on a status change instead of duplicating it', () => {
        const next = applyDelta(
            { presence: [person('a', 'Ada')], hub: [] },
            delta('status', 'room', person('a', 'Ada', 'away')),
        );

        expect(next.presence).toHaveLength(1);
        expect(next.presence[0]?.status).toBe('away');
    });

    it('removes a person from the group they left, and only that group', () => {
        const ada = person('a', 'Ada');
        const next = applyDelta(
            { presence: [ada], hub: [ada] },
            delta('left', 'hub', ada),
        );

        expect(next.hub).toEqual([]);
        expect(next.presence).toHaveLength(1);
    });
});
