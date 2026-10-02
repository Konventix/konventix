import { describe, expect, it } from 'vitest';
import {
    actionForKey,
    keyBelongsElsewhere,
    neighbourIndex,
    swipeAction,
} from './galleryNav';

describe('galleryNav', () => {
    it('maps arrows, A/D and Escape', () => {
        expect(actionForKey('ArrowLeft')).toBe('previous');
        expect(actionForKey('a')).toBe('previous');
        expect(actionForKey('ArrowRight')).toBe('next');
        expect(actionForKey('D')).toBe('next');
        expect(actionForKey('Escape')).toBe('close');
        expect(actionForKey('x')).toBeNull();
    });

    it('never steals keys from someone typing a comment', () => {
        expect(actionForKey('a', { tagName: 'TEXTAREA' })).toBeNull();
        expect(actionForKey('ArrowLeft', { tagName: 'INPUT' })).toBeNull();
        expect(
            actionForKey('d', { tagName: 'DIV', isContentEditable: true }),
        ).toBeNull();
        expect(actionForKey('Escape', { tagName: 'TEXTAREA' })).toBeNull();
    });

    it('stops at both ends instead of wrapping', () => {
        expect(neighbourIndex(0, 10, 'previous')).toBeNull();
        expect(neighbourIndex(9, 10, 'next')).toBeNull();
        expect(neighbourIndex(4, 10, 'next')).toBe(5);
    });

    it('reads a horizontal swipe and ignores a scroll', () => {
        expect(swipeAction(-80, 10)).toBe('next');
        expect(swipeAction(80, -5)).toBe('previous');
        expect(swipeAction(30, 0)).toBeNull();
        expect(swipeAction(-80, 120)).toBeNull();
    });

    it('leaves chords and other dialogs alone', () => {
        expect(keyBelongsElsewhere({ key: 'ArrowLeft', altKey: true })).toBe(
            true,
        );
        expect(keyBelongsElsewhere({ key: 'ArrowRight', shiftKey: true })).toBe(
            true,
        );
        expect(
            keyBelongsElsewhere({ key: 'Escape', defaultPrevented: true }),
        ).toBe(true);
        expect(keyBelongsElsewhere({ key: 'ArrowLeft' })).toBe(false);
        expect(keyBelongsElsewhere({ key: 'D', shiftKey: true })).toBe(false);

        const inDialog = {
            closest: (selector: string) =>
                selector.includes('role="dialog"') ? {} : null,
        };
        const outside = { closest: () => null };
        expect(keyBelongsElsewhere({ key: 'Escape' }, inDialog)).toBe(true);
        expect(keyBelongsElsewhere({ key: 'Escape' }, outside)).toBe(false);
    });
});
