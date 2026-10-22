import { describe, expect, it } from 'vitest';
import { rowTicketFiguresText } from './rowTicketFigures';

describe('rowTicketFiguresText', () => {
    it('reads rows, people and seats, the seats being what the bar counts', () => {
        expect(rowTicketFiguresText({ rows: 1, people: 6, seats: 10 })).toBe(
            '1 row · 6 people · 10 seats',
        );
    });

    it('says one person in the singular and several rows in the plural', () => {
        expect(rowTicketFiguresText({ rows: 3, people: 3, seats: 24 })).toBe(
            '3 rows · 3 people · 24 seats',
        );
        expect(rowTicketFiguresText({ rows: 1, people: 1, seats: 2 })).toBe(
            '1 row · 1 person · 2 seats',
        );
    });

    it('prints a type that has sold nothing yet in the plural', () => {
        expect(rowTicketFiguresText({ rows: 0, people: 0, seats: 0 })).toBe(
            '0 rows · 0 people · 0 seats',
        );
    });
});
