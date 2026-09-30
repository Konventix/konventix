import { describe, expect, it } from 'vitest';
import { createOverlayKeyBuffer, shouldRefocusWedge } from './wedge';

describe('shouldRefocusWedge', () => {
    it('refocuses when focus went nowhere', () => {
        expect(shouldRefocusWedge(null, false, false)).toBe(true);
    });

    it('never refocuses while an overlay is open', () => {
        expect(shouldRefocusWedge(null, false, true)).toBe(false);
        expect(shouldRefocusWedge({ tagName: 'SECTION' }, true, true)).toBe(
            false,
        );
    });

    it('leaves focus that moved outside the screen alone', () => {
        expect(shouldRefocusWedge({ tagName: 'DIV' }, false, false)).toBe(
            false,
        );
    });

    it('leaves text fields and buttons inside the screen alone', () => {
        expect(shouldRefocusWedge({ tagName: 'INPUT' }, true, false)).toBe(
            false,
        );
        expect(shouldRefocusWedge({ tagName: 'button' }, true, false)).toBe(
            false,
        );
    });

    it('takes focus back from inert elements inside the screen', () => {
        expect(shouldRefocusWedge({ tagName: 'DIV' }, true, false)).toBe(true);
    });
});

describe('createOverlayKeyBuffer', () => {
    function typeCode(
        buffer: ReturnType<typeof createOverlayKeyBuffer>,
        text: string,
        startAt: number,
        gap: number,
    ) {
        let at = startAt;

        for (const key of text) {
            expect(buffer.push(key, at)).toEqual({
                consumed: false,
                code: null,
            });
            at += gap;
        }

        return at;
    }

    it('accumulates fast characters and emits the code on Enter, consuming the key', () => {
        const buffer = createOverlayKeyBuffer();
        const end = typeCode(buffer, 'KVX1.abc.def', 1000, 10);

        expect(buffer.push('Enter', end)).toEqual({
            consumed: true,
            code: 'KVX1.abc.def',
        });
    });

    it('starts empty after a code was emitted', () => {
        const buffer = createOverlayKeyBuffer();
        const end = typeCode(buffer, 'KVX1.abc.def', 1000, 10);

        buffer.push('Enter', end);

        expect(buffer.push('Enter', end + 10)).toEqual({
            consumed: false,
            code: null,
        });
    });

    it('a pause longer than the gap resets the buffer', () => {
        const buffer = createOverlayKeyBuffer({ gapMs: 100 });
        const end = typeCode(buffer, 'KVX1.abc', 1000, 10);

        // The operator (or a stalled scanner) comes back later: the old
        // characters are gone, what follows is a new, too short, buffer.
        buffer.push('x', end + 500);

        expect(buffer.push('Enter', end + 510)).toEqual({
            consumed: false,
            code: null,
        });
    });

    it('ordinary key presses of an operator never produce a code', () => {
        const buffer = createOverlayKeyBuffer();

        // Tab to a button, Space, Enter, spaced far apart like a human.
        expect(buffer.push('Tab', 1000)).toEqual({
            consumed: false,
            code: null,
        });
        expect(buffer.push(' ', 2000)).toEqual({ consumed: false, code: null });
        expect(buffer.push('Enter', 3000)).toEqual({
            consumed: false,
            code: null,
        });
        expect(buffer.push('Enter', 4000)).toEqual({
            consumed: false,
            code: null,
        });
    });

    it('a lone Enter or a short burst is left to the focused button', () => {
        const buffer = createOverlayKeyBuffer({ minLength: 6 });

        expect(buffer.push('Enter', 1000)).toEqual({
            consumed: false,
            code: null,
        });

        const end = typeCode(buffer, 'abc', 2000, 5);

        expect(buffer.push('Enter', end)).toEqual({
            consumed: false,
            code: null,
        });
    });

    it('ignores modifiers and navigation keys inside a burst', () => {
        const buffer = createOverlayKeyBuffer();
        let at = 1000;

        for (const key of 'KVX1.abc') {
            buffer.push(key, at);
            at += 5;
            buffer.push('Shift', at);
            at += 5;
        }

        expect(buffer.push('Enter', at)).toEqual({
            consumed: true,
            code: 'KVX1.abc',
        });
    });

    it('reset() drops a half-typed code', () => {
        const buffer = createOverlayKeyBuffer();
        const end = typeCode(buffer, 'KVX1.abc.def', 1000, 5);

        buffer.reset();

        expect(buffer.push('Enter', end)).toEqual({
            consumed: false,
            code: null,
        });
    });
});
