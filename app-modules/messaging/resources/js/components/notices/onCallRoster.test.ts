import { describe, expect, it } from 'vitest';
import {
    addPerson,
    addSlot,
    crossesMidnight,
    removePerson,
    removeSlot,
    slotError,
    slotsOfDay,
    toPayload,
} from './onCallRoster';
import type { SlotDraft } from './onCallRoster';

const slot = (
    key: string,
    weekday: number,
    startsAt: string,
    endsAt: string,
    userIds: string[] = [],
): SlotDraft => ({ key, weekday, startsAt, endsAt, userIds });

describe('onCallRoster', () => {
    it('adds an evening slot for the weekday and removes it by key', () => {
        const added = addSlot([], 5);

        expect(added).toHaveLength(1);
        expect(added[0]).toMatchObject({
            weekday: 5,
            startsAt: '18:00',
            endsAt: '08:00',
            userIds: [],
        });
        expect(removeSlot(added, added[0].key)).toEqual([]);
    });

    it('adds a person once and removes them from one slot only', () => {
        const slots = [
            slot('a', 1, '08:00', '18:00'),
            slot('b', 2, '08:00', '18:00', ['u']),
        ];

        const added = addPerson(addPerson(slots, 'a', 'u'), 'a', 'u');

        expect(added[0].userIds).toEqual(['u']);
        expect(removePerson(added, 'a', 'u')[0].userIds).toEqual([]);
        expect(removePerson(added, 'a', 'u')[1].userIds).toEqual(['u']);
    });

    it('lists a weekday’s slots by start with their index in the whole list', () => {
        const slots = [
            slot('late', 3, '18:00', '23:00'),
            slot('other', 4, '08:00', '09:00'),
            slot('early', 3, '06:00', '08:00'),
        ];

        expect(
            slotsOfDay(slots, 3).map((entry) => [entry.slot.key, entry.index]),
        ).toEqual([
            ['early', 2],
            ['late', 0],
        ]);
    });

    it('knows a slot that runs past midnight', () => {
        expect(crossesMidnight({ startsAt: '22:00', endsAt: '06:00' })).toBe(
            true,
        );
        expect(crossesMidnight({ startsAt: '22:00', endsAt: '00:00' })).toBe(
            true,
        );
        expect(crossesMidnight({ startsAt: '08:00', endsAt: '18:00' })).toBe(
            false,
        );
    });

    it('builds the payload without the keys', () => {
        expect(toPayload([slot('a', 1, '08:00', '18:00', ['u'])])).toEqual({
            slots: [
                {
                    weekday: 1,
                    startsAt: '08:00',
                    endsAt: '18:00',
                    userIds: ['u'],
                },
            ],
        });
    });

    it('finds the error of a field or of one of its people', () => {
        const errors = {
            'slots.0.endsAt': 'same',
            'slots.1.userIds.2': 'bad id',
        };

        expect(slotError(errors, 0, 'endsAt')).toBe('same');
        expect(slotError(errors, 1, 'userIds')).toBe('bad id');
        expect(slotError(errors, 1, 'endsAt')).toBeUndefined();
    });
});
