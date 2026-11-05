import { describe, expect, it } from 'vitest';
import {
    LABEL_MAX,
    crewTag,
    filterCrew,
    filterNames,
    forgetName,
    freeTextTag,
    isStale,
    isValidTag,
    operatorFields,
    rememberName,
    SAVED_NAMES_MAX,
    sanitiseSavedNames,
    withOperator,
} from './nameTag';
import type { CrewMember } from './nameTag';

const kim: CrewMember = {
    user_id: '01j0000000000000000000kim1',
    display_name: 'Kim Kraft',
};
const adam: CrewMember = {
    user_id: '01j00000000000000000adam1',
    display_name: 'Adam Aal',
};
const zoe: CrewMember = {
    user_id: '01j00000000000000000zoe01',
    display_name: 'Zoë Zander',
};
const crew = [adam, kim, zoe];

describe('filterCrew', () => {
    it("returns everybody, in the server's order, for an empty query", () => {
        expect(filterCrew(crew, '')).toEqual(crew);
        expect(filterCrew(crew, '   ')).toEqual(crew);
    });

    it('matches a part of a name, ignoring case', () => {
        expect(filterCrew(crew, 'KRA')).toEqual([kim]);
    });

    it('matches through diacritics in either direction', () => {
        expect(filterCrew(crew, 'zoe')).toEqual([zoe]);
        expect(filterCrew(crew, 'zoë')).toEqual([zoe]);
    });

    it('matches words in any order', () => {
        expect(filterCrew(crew, 'aal adam')).toEqual([adam]);
    });

    it('finds a German name with and without the umlaut', () => {
        const mueller: CrewMember = {
            user_id: '01j000000000000000mueller1',
            display_name: 'Müller',
        };

        expect(filterCrew([mueller, kim], 'mul')).toEqual([mueller]);
        expect(filterCrew([mueller, kim], 'mül')).toEqual([mueller]);
    });

    it('returns nobody for a stranger', () => {
        expect(filterCrew(crew, 'xyz')).toEqual([]);
    });
});

describe('freeTextTag', () => {
    it('trims and collapses whitespace', () => {
        expect(freeTextTag('  Kim   from the  bar ')).toEqual({
            user_id: null,
            label: 'Kim from the bar',
        });
    });

    it('is nothing for blank input', () => {
        expect(freeTextTag('   ')).toBeNull();
        expect(freeTextTag('')).toBeNull();
    });

    it('cuts at 60 characters, counting code points like the server does', () => {
        expect(
            Array.from(freeTextTag('x'.repeat(80))?.label ?? ''),
        ).toHaveLength(LABEL_MAX);
        expect(
            Array.from(freeTextTag('😀'.repeat(80))?.label ?? ''),
        ).toHaveLength(LABEL_MAX);
    });
});

describe('operatorFields', () => {
    it('uploads a crew member as the user id alone, never the name', () => {
        expect(operatorFields(crewTag(kim))).toEqual({
            operator_user_id: '01j0000000000000000000kim1',
        });
    });

    it('uploads free text as the label alone', () => {
        expect(operatorFields(freeTextTag('Kim from the bar'))).toEqual({
            operator_label: 'Kim from the bar',
        });
    });

    it('uploads nothing without a name tag', () => {
        expect(operatorFields(null)).toEqual({});
    });

    it('is merged into a scan without disturbing it', () => {
        const scan = { client_scan_id: 's1', direction: 'in' as const };

        expect(withOperator(scan, crewTag(adam))).toEqual({
            client_scan_id: 's1',
            direction: 'in',
            operator_user_id: adam.user_id,
        });
        expect(withOperator(scan, null)).toEqual(scan);
    });
});

describe('isValidTag', () => {
    it('accepts what this module produces', () => {
        expect(isValidTag(crewTag(kim))).toBe(true);
        expect(isValidTag(freeTextTag('Kim'))).toBe(true);
    });

    it('rejects anything else read back from storage', () => {
        expect(isValidTag(null)).toBe(false);
        expect(isValidTag('Kim')).toBe(false);
        expect(isValidTag({})).toBe(false);
        expect(isValidTag({ user_id: null, label: '' })).toBe(false);
        expect(isValidTag({ user_id: 7, label: 'Kim' })).toBe(false);
        expect(
            isValidTag({ user_id: null, label: 'x'.repeat(LABEL_MAX + 1) }),
        ).toBe(false);
    });

    it('rejects an empty user id (it would upload as a crew member nobody is)', () => {
        expect(isValidTag({ user_id: '', label: 'Kim' })).toBe(false);
    });

    it('caps free text only: a crew tag keeps a display name longer than 60', () => {
        const long = 'K'.repeat(LABEL_MAX + 20);

        expect(isValidTag({ user_id: kim.user_id, label: long })).toBe(true);
        expect(isValidTag({ user_id: null, label: long })).toBe(false);
    });
});

describe('isStale', () => {
    it('is false for free text and for a crew member still on the list', () => {
        expect(isStale(freeTextTag('Kim'), crew)).toBe(false);
        expect(isStale(crewTag(kim), crew)).toBe(false);
        expect(isStale(null, crew)).toBe(false);
    });

    it('is true once the crew member left the list (kept, not replaced)', () => {
        expect(isStale(crewTag(kim), [adam, zoe])).toBe(true);
    });

    it('is not evaluated while the crew list is unknown', () => {
        // null = never synced, or an older server that omits `crew`.
        expect(isStale(crewTag(kim), null)).toBe(false);
    });
});

describe('operatorFields label cap', () => {
    it("applies the queue's code-point cap to a stored free-text label", () => {
        const fields = operatorFields({
            user_id: null,
            label: '😀'.repeat(80),
        });

        expect(Array.from(fields.operator_label ?? '')).toHaveLength(LABEL_MAX);
    });
});

describe('saved names (#671)', () => {
    it('puts the latest use first and keeps the latest spelling of a duplicate', () => {
        let names = rememberName([], 'Zoë Zander');
        names = rememberName(names, 'Adam Aal');
        names = rememberName(names, 'zoe  zander');

        expect(names).toEqual(['zoe zander', 'Adam Aal']);
    });

    it('keeps at most 20, dropping the oldest', () => {
        let names: string[] = [];

        for (let i = 0; i < 25; i++) {
            names = rememberName(names, `Name ${i}`);
        }

        expect(names).toHaveLength(SAVED_NAMES_MAX);
        expect(names[0]).toBe('Name 24');
        expect(names).not.toContain('Name 4');
    });

    it('ignores blank input and caps a long name like a typed tag', () => {
        expect(rememberName(['Kim'], '   ')).toEqual(['Kim']);
        expect(Array.from(rememberName([], 'x'.repeat(100))[0])).toHaveLength(
            LABEL_MAX,
        );
    });

    it('forgets by key, ignoring case and accents', () => {
        expect(forgetName(['Zoë', 'Kim'], 'ZOE')).toEqual(['Kim']);
    });

    it('reads back only well-formed, distinct labels, capped', () => {
        const stored = [
            'Kim',
            'kim',
            '',
            '   ',
            42,
            null,
            { label: 'x' },
            'x'.repeat(LABEL_MAX + 1),
            ' Adam ',
        ];

        expect(sanitiseSavedNames(stored)).toEqual(['Kim', 'Adam']);
        expect(sanitiseSavedNames('Kim')).toEqual([]);
        expect(sanitiseSavedNames(undefined)).toEqual([]);
        expect(
            sanitiseSavedNames(Array.from({ length: 50 }, (_, i) => `N${i}`)),
        ).toHaveLength(SAVED_NAMES_MAX);
    });

    it('filters like the crew list: every word, case and accents ignored', () => {
        expect(filterNames(['Zoë Zander', 'Adam Aal'], 'zoe zan')).toEqual([
            'Zoë Zander',
        ]);
        expect(filterNames(['Kim'], '')).toEqual(['Kim']);
    });
});
