import { describe, expect, it } from 'vitest';
import {
    createFieldBurstGuard,
    createOverlayKeyBuffer,
    shouldRefocusWedge,
} from './wedge';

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

describe('createFieldBurstGuard', () => {
    type Fields = { query: string };
    const type = (
        guard: ReturnType<typeof createFieldBurstGuard<Fields>>,
        text: string,
        start: number,
        field: { value: string },
    ) => {
        let at = start;

        for (const char of text) {
            guard.push(char, at, { query: field.value });
            field.value += char; // the browser inserts the key after the keydown
            at += 5;
        }

        return at;
    };

    it('puts the field back to its pre-burst value when a scanner burst ends in Enter', () => {
        const guard = createFieldBurstGuard<Fields>();
        const field = { value: 'ki' }; // the operator had typed "ki"
        const end = type(guard, 'ABC-123456', 1000, field);

        // Burst of 10 keys, 5 ms apart, then Enter: consumed, restore "ki".
        expect(guard.push('Enter', end, { query: field.value })).toEqual({
            consumed: true,
            restore: { query: 'ki' },
        });
    });

    it('leaves a person typing slowly alone', () => {
        const guard = createFieldBurstGuard<Fields>();
        const field = { value: '' };

        // 300 ms between keys: each is its own "burst", never 6 in a row.
        for (const [i, char] of [...'kraft!'].entries()) {
            guard.push(char, i * 300, { query: field.value });
            field.value += char;
        }

        expect(guard.push('Enter', 2000, { query: field.value })).toEqual({
            consumed: false,
            restore: null,
        });
    });

    it('does not consume an Enter after a short burst', () => {
        const guard = createFieldBurstGuard<Fields>();
        const field = { value: '' };
        const end = type(guard, 'abc', 0, field);

        expect(guard.push('Enter', end, { query: field.value }).consumed).toBe(
            false,
        );
    });
});
