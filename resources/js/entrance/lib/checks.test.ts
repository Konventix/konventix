import { describe, expect, it } from 'vitest';
import { hasKnownEntry, outcomesFor, owedChecks } from './checks';
import type { EventDoorCheck } from './checks';
import type { DoorCondition } from './store';

const student: DoorCondition = {
    key: 'student',
    label: 'Student ticket',
    document_hint: 'Bring a valid student ID',
};
const wristband: EventDoorCheck = {
    key: '01j0wristband',
    label: 'Wristband handed out',
    scope: 'first_entry',
};
const bag: EventDoorCheck = {
    key: '01j0bag',
    label: 'Bag check',
    scope: 'every_entry',
};

describe('owedChecks', () => {
    it('lists the ticket checks first, then the event checks, on a first entry', () => {
        expect(owedChecks([student], [wristband, bag], false)).toEqual([
            {
                key: 'student',
                label: 'Student ticket',
                hint: 'Bring a valid student ID',
                source: 'type',
            },
            {
                key: '01j0wristband',
                label: 'Wristband handed out',
                hint: null,
                source: 'event',
            },
            { key: '01j0bag', label: 'Bag check', hint: null, source: 'event' },
        ]);
    });

    it('drops a first_entry check once an earlier entry is known and keeps every_entry', () => {
        expect(
            owedChecks([], [wristband, bag], true).map((c) => c.key),
        ).toEqual(['01j0bag']);
    });

    it('drops an event check whose key an earlier check already owes (type wins)', () => {
        const clash: EventDoorCheck = {
            key: 'student',
            label: 'Other',
            scope: 'every_entry',
        };

        expect(
            owedChecks([student], [clash], false).map((c) => c.source),
        ).toEqual(['type']);
    });

    it('owes nothing when nothing is declared', () => {
        expect(owedChecks([], [], false)).toEqual([]);
    });

    it('keeps a ticket check whatever is known about earlier entries', () => {
        expect(owedChecks([student], [], true).map((c) => c.key)).toEqual([
            'student',
        ]);
    });
});

describe('hasKnownEntry', () => {
    const row = (
        admission_id: string,
        direction: 'in' | 'out',
        accepted: boolean,
        cancelled = false,
    ) => ({
        admission_id,
        direction,
        accepted,
        ...(cancelled ? { cancelled: true as const } : {}),
    });

    it('knows an entry from the delta feed', () => {
        expect(hasKnownEntry('a1', new Set(['a1']), [])).toBe(true);
    });

    it("knows an entry from an accepted IN in this device's own history", () => {
        expect(hasKnownEntry('a1', new Set(), [row('a1', 'in', true)])).toBe(
            true,
        );
    });

    it('does not count a rejected scan, an OUT scan or another admission', () => {
        expect(
            hasKnownEntry('a1', new Set(), [
                row('a1', 'in', false),
                row('a1', 'out', true),
                row('a2', 'in', true),
            ]),
        ).toBe(false);
    });

    it('does not count an undone check-in, so the first-entry check is owed again', () => {
        expect(
            hasKnownEntry('a1', new Set(), [row('a1', 'in', true, true)]),
        ).toBe(false);
    });
});

describe('outcomesFor', () => {
    const owed = owedChecks([student], [wristband], false);

    it('tags event answers and leaves ticket answers in the ADR-0066 shape', () => {
        expect(
            outcomesFor(owed, {
                student: 'confirmed',
                '01j0wristband': 'refused',
            }),
        ).toEqual([
            { key: 'student', outcome: 'confirmed' },
            { key: '01j0wristband', outcome: 'refused', source: 'event' },
        ]);
    });

    it('leaves out a check nobody answered and ignores an answer to a check that was not owed', () => {
        expect(
            outcomesFor(owed, {
                '01j0wristband': 'confirmed',
                stray: 'confirmed',
            }),
        ).toEqual([
            { key: '01j0wristband', outcome: 'confirmed', source: 'event' },
        ]);
    });
});
