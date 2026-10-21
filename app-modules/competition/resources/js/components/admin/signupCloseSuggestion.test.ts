import { describe, expect, it } from 'vitest';
import { offerSignupClose, prefillSignupClose } from './signupCloseSuggestion';

describe('offerSignupClose', () => {
    it('offers the event start while the field is empty or holds another moment', () => {
        expect(offerSignupClose('', '2026-11-20T10:00')).toBe(true);
        expect(offerSignupClose('2026-11-19T12:00', '2026-11-20T10:00')).toBe(
            true,
        );
    });

    it('offers nothing when the event has no start, or the field already holds it', () => {
        expect(offerSignupClose('', null)).toBe(false);
        expect(offerSignupClose('', '')).toBe(false);
        expect(offerSignupClose('2026-11-20T10:00', '2026-11-20T10:00')).toBe(
            false,
        );
    });
});

describe('prefillSignupClose', () => {
    it('fills an empty, untouched field with the suggestion', () => {
        expect(prefillSignupClose('', false, '2026-11-20T10:00')).toBe(
            '2026-11-20T10:00',
        );
    });

    it('never overwrites what the organizer typed, or cleared on purpose', () => {
        expect(
            prefillSignupClose('2026-11-19T12:00', false, '2026-11-20T10:00'),
        ).toBeNull();
        expect(prefillSignupClose('', true, '2026-11-20T10:00')).toBeNull();
    });

    it('fills nothing when there is no suggestion', () => {
        expect(prefillSignupClose('', false, null)).toBeNull();
        expect(prefillSignupClose('', false, '')).toBeNull();
    });
});
