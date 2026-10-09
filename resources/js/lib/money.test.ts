import { beforeEach, describe, expect, it, vi } from 'vitest';

const language = vi.hoisted(() => ({ value: 'de' }));

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => language.value,
}));

import { formatMoney } from './money';

/** Intl separates number and symbol with a no-break space. */
function plain(text: string): string {
    return text.replace(/ /g, ' ');
}

describe('formatMoney (#447)', () => {
    beforeEach(() => {
        language.value = 'de';
    });

    it('prints German as 15,00 €', () => {
        expect(plain(formatMoney('15.00', 'EUR'))).toBe('15,00 €');
    });

    it('localises the bare number when no currency is known', () => {
        expect(formatMoney('15', null)).toBe('15,00');
        language.value = 'en';
        expect(formatMoney('15', undefined)).toBe('15.00');
    });

    it('prints English as €15.00', () => {
        language.value = 'en';

        expect(formatMoney('15.00', 'EUR')).toBe('€15.00');
    });

    it('treats the formal German overlay as German', () => {
        language.value = 'de_formal';

        expect(plain(formatMoney('15.00', 'EUR'))).toBe('15,00 €');
    });

    it('falls back to German for an unknown locale', () => {
        language.value = 'xx_YY';

        expect(plain(formatMoney('15.00', 'EUR'))).toBe('15,00 €');
    });

    it('keeps up to four decimals', () => {
        expect(plain(formatMoney('15.1234', 'EUR'))).toBe('15,1234 €');
    });

    it('pads a whole amount to two decimals', () => {
        expect(plain(formatMoney('15', 'EUR'))).toBe('15,00 €');
    });

    it('falls back to amount and code for an invalid currency', () => {
        expect(formatMoney('15.00', 'not-a-currency')).toBe(
            '15.00 not-a-currency',
        );
    });
});
