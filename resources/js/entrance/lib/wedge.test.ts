import { describe, expect, it } from 'vitest';
import { shouldRefocusWedge } from './wedge';

describe('shouldRefocusWedge', () => {
    it('refocuses when focus went nowhere', () => {
        expect(shouldRefocusWedge(null, false, false)).toBe(true);
    });

    it('never refocuses while an overlay is open', () => {
        expect(shouldRefocusWedge(null, false, true)).toBe(false);
        expect(shouldRefocusWedge({ tagName: 'SECTION' }, true, true)).toBe(false);
    });

    it('leaves focus that moved outside the screen alone', () => {
        expect(shouldRefocusWedge({ tagName: 'DIV' }, false, false)).toBe(false);
    });

    it('leaves text fields and buttons inside the screen alone', () => {
        expect(shouldRefocusWedge({ tagName: 'INPUT' }, true, false)).toBe(false);
        expect(shouldRefocusWedge({ tagName: 'button' }, true, false)).toBe(false);
    });

    it('takes focus back from inert elements inside the screen', () => {
        expect(shouldRefocusWedge({ tagName: 'DIV' }, true, false)).toBe(true);
    });
});
