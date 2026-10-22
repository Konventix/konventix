// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clearFunctionalStorage } from '@/lib/cookiePreferences';
import { memoryKey, readLastView, writeLastView } from './planViewMemory';
import { EMPTY_PLAN_VIEW_PARAMS } from './planViewParams';

/**
 * D-RES-03: the last view is remembered per device, in `localStorage`, and
 * only while functional storage is allowed — the `useAppearance` pattern.
 * Refused, nothing is read or written and what an earlier "yes" left is
 * removed; a browser that blocks site data must not break the page.
 */
const event = '01JEVENT000000000000000000';
const params = {
    ...EMPTY_PLAN_VIEW_PARAMS,
    planId: '01JPLAN0000000000000000000',
    quarterTurns: 2 as const,
    view: { panX: 100, panY: 200, zoom: 1.5 },
};

function consent(value: 'yes' | 'no' | 'unset'): void {
    document.cookie =
        value === 'unset'
            ? 'cookie_preferences=; max-age=0; path=/'
            : `cookie_preferences=functional=${value === 'yes' ? 1 : 0}; path=/`;
}

beforeEach(() => {
    localStorage.clear();
    consent('unset');
});

afterEach(() => {
    vi.restoreAllMocks();
    consent('unset');
});

describe('with functional storage allowed', () => {
    it.each(['unset', 'yes'] as const)(
        'remembers the view of an event when the visitor has said %s',
        (state) => {
            consent(state);

            writeLastView(event, params);

            expect(localStorage.getItem(memoryKey(event))).toBe(
                'plan=01JPLAN0000000000000000000&turns=2&x=100&y=200&zoom=1.5',
            );
            expect(readLastView(event)).toEqual(params);
        },
    );

    it('keeps one view per event', () => {
        writeLastView(event, params);
        writeLastView('01JOTHER000000000000000000', {
            ...EMPTY_PLAN_VIEW_PARAMS,
            quarterTurns: 1,
        });

        expect(readLastView(event)).toEqual(params);
        expect(readLastView('01JOTHER000000000000000000')?.quarterTurns).toBe(
            1,
        );
        expect(readLastView('01JNEVER000000000000000000')).toBeNull();
    });

    it('reads what was stored through the same validation as a URL', () => {
        localStorage.setItem(memoryKey(event), 'turns=9&x=1&y=2&zoom=900');

        expect(readLastView(event)).toEqual({
            ...EMPTY_PLAN_VIEW_PARAMS,
            view: { panX: 1, panY: 2, zoom: 8 },
        });
    });
});

describe('with functional storage refused', () => {
    beforeEach(() => consent('no'));

    it('reads nothing, even what is there', () => {
        localStorage.setItem(memoryKey(event), 'turns=2');

        expect(readLastView(event)).toBeNull();
    });

    it('writes nothing and removes what an earlier yes left', () => {
        localStorage.setItem(memoryKey(event), 'turns=2');

        writeLastView(event, params);

        expect(localStorage.getItem(memoryKey(event))).toBeNull();
    });
});

describe('when site data is blocked', () => {
    it('neither reads nor writes through a throwing storage', () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new DOMException('blocked', 'SecurityError');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new DOMException('blocked', 'SecurityError');
        });

        expect(readLastView(event)).toBeNull();
        expect(() => writeLastView(event, params)).not.toThrow();
    });
});

describe('withdrawing the consent', () => {
    it('clears every remembered view and leaves other keys alone', () => {
        writeLastView(event, params);
        writeLastView('01JOTHER000000000000000000', params);
        localStorage.setItem('staffing.roster.view', 'timeline');

        clearFunctionalStorage();

        expect(readLastView(event)).toBeNull();
        expect(readLastView('01JOTHER000000000000000000')).toBeNull();
        expect(localStorage.getItem('staffing.roster.view')).toBe('timeline');
    });
});

describe('an embedding keeps a view of its own (F3c)', () => {
    it('names the surface in the key, under the same prefix the consent clears', () => {
        expect(memoryKey(event, 'assign')).toBe(`${memoryKey(event)}.assign`);
        expect(memoryKey(event, 'assign')).not.toBe(
            memoryKey(event, 'admission-desk'),
        );
    });

    it("reads and writes the surface's key, never the page's", () => {
        writeLastView(event, params, 'assign');

        expect(readLastView(event, 'assign')).toEqual(params);
        expect(readLastView(event)).toBeNull();
        expect(readLastView(event, 'competition-desk')).toBeNull();
    });

    it('is cleared with the rest when the consent is withdrawn', () => {
        writeLastView(event, params);
        writeLastView(event, params, 'assign');
        writeLastView(event, params, 'admission-desk');

        clearFunctionalStorage();

        expect(readLastView(event)).toBeNull();
        expect(readLastView(event, 'assign')).toBeNull();
        expect(readLastView(event, 'admission-desk')).toBeNull();
    });

    it('is forgotten when functional storage is refused', () => {
        writeLastView(event, params, 'assign');
        consent('no');

        writeLastView(event, params, 'assign');

        expect(localStorage.getItem(memoryKey(event, 'assign'))).toBeNull();
    });
});
