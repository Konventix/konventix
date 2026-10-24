import { describe, expect, it } from 'vitest';
import {
    editorSummary,
    namesAHiddenType,
    typesOfEvent,
    withTypeToggled,
} from './ticketStatsEditor';

type Block = Konventix.Registration.Data.TicketStatsBlockData;
type EditorType = Konventix.Registration.Data.TicketStatsEditorTypeData;

const types: EditorType[] = [
    { id: 'a', eventId: 'e1', name: 'Early Bird', visibility: 'public' },
    { id: 'b', eventId: 'e1', name: 'Crew', visibility: 'invite_only' },
    { id: 'c', eventId: 'e2', name: 'Other', visibility: 'public' },
];

function block(overrides: Partial<Block> = {}): Block {
    return {
        eventId: 'e1',
        mode: 'event',
        registrationTypeIds: [],
        display: 'numbers',
        fewLeftThreshold: 10,
        label: null,
        ...overrides,
    };
}

describe('typesOfEvent', () => {
    it('keeps the types of the picked event', () => {
        expect(typesOfEvent({ types }, 'e1').map((type) => type.id)).toEqual([
            'a',
            'b',
        ]);
        expect(typesOfEvent({ types }, '')).toEqual([]);
    });

    it('offers nothing when the brand contributed no options', () => {
        expect(typesOfEvent(undefined, 'e1')).toEqual([]);
    });
});

describe('withTypeToggled', () => {
    const available = types.slice(0, 2);

    it('adds and removes a type, in the order of the list', () => {
        expect(withTypeToggled(available, ['b'], 'a', true)).toEqual([
            'a',
            'b',
        ]);
        expect(withTypeToggled(available, ['a', 'b'], 'a', false)).toEqual([
            'b',
        ]);
    });

    it('drops a type that is not on the list any more', () => {
        expect(withTypeToggled(available, ['a', 'gone'], 'b', true)).toEqual([
            'a',
            'b',
        ]);
    });
});

describe('namesAHiddenType', () => {
    it('is true only for a selected type that is link or invitation only', () => {
        expect(namesAHiddenType(types, ['a'])).toBe(false);
        expect(namesAHiddenType(types, ['a', 'b'])).toBe(true);
        expect(namesAHiddenType(types, [])).toBe(false);
    });
});

describe('editorSummary', () => {
    it('asks for an event first', () => {
        expect(editorSummary(block({ eventId: '' }), null, [])).toBe(
            'Choose an event to see what this block will show.',
        );
    });

    it('says what the sum covers', () => {
        expect(editorSummary(block(), 'Wintercon', types)).toBe(
            'Tickets sold for Wintercon, as one sum over every registration type. Exact numbers with a bar.',
        );
        expect(
            editorSummary(
                block({ registrationTypeIds: ['a', 'b'] }),
                'Wintercon',
                types,
            ),
        ).toContain('as one sum over Early Bird, Crew.');
    });

    it('lists the selected types one line each, and asks for a selection', () => {
        expect(
            editorSummary(
                block({ mode: 'types', registrationTypeIds: ['a'] }),
                'Wintercon',
                types,
            ),
        ).toContain('one line per registration type: Early Bird.');
        expect(
            editorSummary(block({ mode: 'types' }), 'Wintercon', types),
        ).toContain('Choose at least one registration type to list.');
    });

    it('says the block shows nothing when the stored selection is only types the picker no longer offers (D-REG-34)', () => {
        const offered = types.slice(0, 2);

        // Event mode: not "one sum over every registration type", the page counts none of these.
        expect(
            editorSummary(
                block({ registrationTypeIds: ['grantless'] }),
                'Wintercon',
                offered,
            ),
        ).toContain(
            'The selected registration types are no longer offered, so this block shows nothing.',
        );
        // Types mode: the existing ask for a selection says it already.
        expect(
            editorSummary(
                block({ mode: 'types', registrationTypeIds: ['grantless'] }),
                'Wintercon',
                offered,
            ),
        ).toContain('Choose at least one registration type to list.');
    });

    it('still counts the offered types of a selection that also holds a type that is gone', () => {
        expect(
            editorSummary(
                block({ registrationTypeIds: ['a', 'grantless'] }),
                'Wintercon',
                types.slice(0, 2),
            ),
        ).toContain('as one sum over Early Bird.');
    });

    it('names the threshold of a status-only block, or that it is never shown', () => {
        expect(
            editorSummary(
                block({ display: 'status', fewLeftThreshold: 5 }),
                'Wintercon',
                types,
            ),
        ).toContain('at 5 places left or fewer.');
        expect(
            editorSummary(
                block({ display: 'status', fewLeftThreshold: 0 }),
                'Wintercon',
                types,
            ),
        ).toContain('is never shown.');
    });
});
