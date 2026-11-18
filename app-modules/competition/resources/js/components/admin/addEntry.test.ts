import { describe, expect, it } from 'vitest';
import { entryIsComplete, mayAddEntry } from './addEntry';

describe('mayAddEntry', () => {
    it('is offered while published and after signup closed', () => {
        expect(mayAddEntry('published')).toBe(true);
        expect(mayAddEntry('signup_closed')).toBe(true);
    });

    it('is not offered for a draft, a running, finished or cancelled competition', () => {
        for (const status of ['draft', 'running', 'finished', 'cancelled']) {
            expect(mayAddEntry(status)).toBe(false);
        }
    });
});

describe('entryIsComplete', () => {
    it('lets a solo entry go without a name', () => {
        expect(entryIsComplete(1, '')).toBe(true);
    });

    it('asks a team contest for a name that is not blank', () => {
        expect(entryIsComplete(5, '')).toBe(false);
        expect(entryIsComplete(5, '   ')).toBe(false);
        expect(entryIsComplete(5, 'Die Kellerkinder')).toBe(true);
    });
});

describe('mayAddEntry for a running Swiss stage (#793)', () => {
    it('is offered while a late entry is still open', () => {
        expect(mayAddEntry('running', true)).toBe(true);
    });

    it('is not offered while running when the limit is reached or late entry is off', () => {
        expect(mayAddEntry('running')).toBe(false);
        expect(mayAddEntry('running', false)).toBe(false);
        expect(mayAddEntry('finished', true)).toBe(false);
    });
});

describe('mayAddEntry for a drawn Swiss stage before the start (#797)', () => {
    it('is offered while signup is closed unless the server gives a reason', () => {
        expect(mayAddEntry('signup_closed', false, null)).toBe(true);
        expect(mayAddEntry('signup_closed', false, 'Late entry is off.')).toBe(
            false,
        );
        expect(mayAddEntry('signup_closed', true, null)).toBe(true);
    });
});
