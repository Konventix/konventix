import { describe, expect, it } from 'vitest';
import { highlightSegments } from '@/lib/consoleSearch';

describe('highlightSegments', () => {
    it('marks the first match, ignoring case and accents', () => {
        expect(highlightSegments('Tamara Weiß', 'weiss')).toEqual([
            { text: 'Tamara ', mark: false },
            { text: 'Weiß', mark: true },
        ]);
        expect(highlightSegments('Mara Lindqvist', 'MARA')).toEqual([
            { text: 'Mara', mark: true },
            { text: ' Lindqvist', mark: false },
        ]);
    });

    it('returns the text unmarked when nothing matches', () => {
        expect(highlightSegments('Marek', 'zz')).toEqual([
            { text: 'Marek', mark: false },
        ]);
        expect(highlightSegments('Marek', '  ')).toEqual([
            { text: 'Marek', mark: false },
        ]);
    });
});
