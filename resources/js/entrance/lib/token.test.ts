import { describe, expect, it } from 'vitest';
import { ticketReference } from './token';

describe('ticketReference', () => {
    it('is the last eight characters, upper-cased, grouped XXXX-XXXX (mirrors TicketReference::of)', () => {
        // 26-char ULID; its last 8 are "ab12cd34" after lower-casing -> "AB12-CD34".
        expect(ticketReference('01j9x3k5m7p9q2r4s6ab12cd34')).toBe('AB12-CD34');
    });

    it('keeps an already upper-case id as is', () => {
        // Last 8 of the 26 characters: "T8V0WXYZ" -> "T8V0-WXYZ".
        expect(ticketReference('01J9X3K5M7P9Q2R4S6T8V0WXYZ')).toBe('T8V0-WXYZ');
    });
});
