// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    SEQUENCE_TIMEOUT_MS,
    createConsoleShortcuts,
    isMacPlatform,
    isTypingTarget,
} from '@/lib/consoleShortcuts';
import type { ShortcutTarget } from '@/lib/consoleShortcuts';

const TARGETS: ShortcutTarget[] = [
    { shortcut: 'd', url: '/admin', label: 'Dashboard', external: false },
    { shortcut: 'e', url: '/admin/events', label: 'Events', external: false },
    {
        shortcut: 's',
        url: '/admin/staffing',
        label: 'Staffing',
        external: false,
    },
    { shortcut: null, url: '/admin/brands', label: 'Brands', external: false },
    { shortcut: 'q', url: '/horizon', label: 'Queues', external: true },
];

type Setup = Partial<{
    plainKeys: boolean;
    suppressed: boolean;
    isMac: boolean;
    targets: ShortcutTarget[];
}>;

function setup(options: Setup = {}) {
    const state = {
        plainKeys: options.plainKeys ?? true,
        suppressed: options.suppressed ?? false,
    };
    const calls = {
        openPalette: vi.fn(),
        openHelp: vi.fn(),
        focusSearch: vi.fn(),
        visit: vi.fn(),
    };
    const shortcuts = createConsoleShortcuts({
        isMac: options.isMac ?? false,
        plainKeys: () => state.plainKeys,
        suppressed: () => state.suppressed,
        targets: () => options.targets ?? TARGETS,
        ...calls,
    });

    window.addEventListener('keydown', shortcuts.handle);

    return {
        state,
        calls,
        shortcuts,
        stop: () => window.removeEventListener('keydown', shortcuts.handle),
    };
}

/** Dispatches a key press at `target` the way a browser does; returns the event. */
function press(
    key: string,
    init: KeyboardEventInit = {},
    target: EventTarget = document.body,
): KeyboardEvent {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...init,
    });

    target.dispatchEvent(event);

    return event;
}

function mount(html: string): HTMLElement {
    const host = document.createElement('div');
    host.innerHTML = html;
    document.body.appendChild(host);

    return host.firstElementChild as HTMLElement;
}

let active: ReturnType<typeof setup> | null = null;

function start(options: Setup = {}) {
    active = setup(options);

    return active;
}

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    active?.stop();
    active = null;
    document.body.innerHTML = '';
    vi.useRealTimers();
});

describe('the keys', () => {
    it('? opens the list, with Shift as a German keyboard types it', () => {
        const { calls } = start();

        // German layout: ? is Shift+ß, whose physical key is "Minus" on a US board.
        const event = press('?', { code: 'Minus', shiftKey: true });

        expect(calls.openHelp).toHaveBeenCalledOnce();
        expect(event.defaultPrevented).toBe(true);
    });

    it('/ goes to the search field and keeps the browser quick find shut', () => {
        const { calls } = start();

        // German layout: / is Shift+7.
        const event = press('/', { code: 'Digit7', shiftKey: true });

        expect(calls.focusSearch).toHaveBeenCalledOnce();
        // Firefox opens quick find from the keypress that follows an unprevented keydown.
        expect(event.defaultPrevented).toBe(true);
    });

    it('s goes to the search field', () => {
        const { calls } = start();

        expect(press('s').defaultPrevented).toBe(true);
        expect(calls.focusSearch).toHaveBeenCalledOnce();
    });

    it('reads event.key, not event.code, so other layouts work', () => {
        const { calls } = start();

        // Dvorak: the key labelled "s" sits where QWERTY has "KeyO"; QWERTZ swaps y and z.
        press('s', { code: 'KeyO' });
        press('g', { code: 'KeyI' });
        press('e', { code: 'KeyD' });

        expect(calls.focusSearch).toHaveBeenCalledOnce();
        expect(calls.visit).toHaveBeenCalledWith(TARGETS[1]);

        // And the physical key of the letter, producing another letter, does not trigger it.
        calls.focusSearch.mockClear();
        press('x', { code: 'KeyS' });

        expect(calls.focusSearch).not.toHaveBeenCalled();
    });

    it('reads / and ? typed with AltGr, which Windows reports as Ctrl+Alt', () => {
        const { calls } = start();
        const event = new KeyboardEvent('keydown', {
            key: '/',
            ctrlKey: true,
            altKey: true,
            bubbles: true,
            cancelable: true,
        });
        event.getModifierState = (name: string) => name === 'AltGraph';

        document.body.dispatchEvent(event);

        expect(calls.focusSearch).toHaveBeenCalledOnce();
    });

    it('does nothing for letters nobody asked for', () => {
        const { calls } = start();

        for (const key of ['a', 'j', 'k', 'e', 'n', '1', 'Enter', ' ']) {
            expect(press(key).defaultPrevented).toBe(false);
        }

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
        expect(calls.openHelp).not.toHaveBeenCalled();
    });

    it('treats capital letters as typing, not as shortcuts', () => {
        const { calls } = start();

        press('S', { shiftKey: true });
        press('G', { shiftKey: true });
        press('E', { shiftKey: true });
        // Caps Lock: capital without Shift.
        press('S');

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('ignores a held key repeating', () => {
        const { calls } = start();

        press('s', { repeat: true });

        expect(calls.focusSearch).not.toHaveBeenCalled();
    });
});

describe('Esc', () => {
    function focusedMain(): HTMLElement {
        const main = mount('<main id="main-content" tabindex="-1"></main>');
        main.focus();

        return main;
    }

    it('takes focus off the main content, where a visit put it', () => {
        const main = focusedMain();
        start();

        press('Escape', {}, main);

        expect(document.activeElement).not.toBe(main);
    });

    it('does so with plain keys switched off, since it is not one', () => {
        const main = focusedMain();
        start({ plainKeys: false });

        press('Escape', {}, main);

        expect(document.activeElement).not.toBe(main);
    });

    it('leaves a focused button alone, so someone tabbing keeps their place', () => {
        const button = mount('<button type="button">Save</button>');
        button.focus();
        start();

        press('Escape', {}, button);

        expect(document.activeElement).toBe(button);
    });

    it('leaves the focus alone while a dialog is open, which has its own Esc', () => {
        const main = focusedMain();
        mount('<div role="dialog"></div>');
        start();

        press('Escape', {}, main);

        expect(document.activeElement).toBe(main);
    });

    it('stays out of a page that owns its keys', () => {
        const main = focusedMain();
        start({ suppressed: true });

        press('Escape', {}, main);

        expect(document.activeElement).toBe(main);
    });

    it('cancels a g that was waiting', () => {
        const { calls } = start();

        press('g');
        press('Escape');
        press('e');

        expect(calls.visit).not.toHaveBeenCalled();
    });
});

describe('g then a letter', () => {
    it('goes to the area the letter belongs to', () => {
        const { calls } = start();

        press('g');
        const second = press('e');

        expect(calls.visit).toHaveBeenCalledExactlyOnceWith(TARGETS[1]);
        expect(second.defaultPrevented).toBe(true);
    });

    it('takes g as the second key: g g goes to its entry and waits no longer', () => {
        const servers = {
            shortcut: 'g',
            url: '/admin/game-ops/servers',
            label: 'Game servers',
            external: false,
        };
        const { calls } = start({ targets: [servers, ...TARGETS] });

        press('g');
        press('g');
        expect(calls.visit).toHaveBeenCalledExactlyOnceWith(servers);

        press('e');
        expect(calls.visit).toHaveBeenCalledTimes(1);
    });

    it('does nothing on the first key alone', () => {
        const { calls } = start();

        const first = press('g');

        expect(calls.visit).not.toHaveBeenCalled();
        expect(first.defaultPrevented).toBe(false);
    });

    it('gives up after the timeout, as GitLab does', () => {
        const { calls } = start();

        press('g');
        vi.advanceTimersByTime(SEQUENCE_TIMEOUT_MS + 1);
        press('e');

        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('still waits just inside the timeout', () => {
        const { calls } = start();

        press('g');
        vi.advanceTimersByTime(SEQUENCE_TIMEOUT_MS - 1);
        press('e');

        expect(calls.visit).toHaveBeenCalledOnce();
    });

    it('is cancelled by any other key, which then does nothing', () => {
        const { calls } = start();

        press('g');
        press('x');
        press('e');

        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('does not run the second key as its own shortcut: g s is staffing, not search', () => {
        const { calls } = start();

        press('g');
        press('s');

        expect(calls.visit).toHaveBeenCalledExactlyOnceWith(TARGETS[2]);
        expect(calls.focusSearch).not.toHaveBeenCalled();
    });

    it('does nothing for a letter no visible entry declares', () => {
        const { calls } = start();

        press('g');
        press('u');

        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('works only for the entries it is handed, so a hidden area has no key', () => {
        const { calls } = start({ targets: [TARGETS[0]] });

        press('g');
        press('e');
        press('g');
        press('d');

        expect(calls.visit).toHaveBeenCalledExactlyOnceWith(TARGETS[0]);
    });

    it('can be pressed again right after a goto', () => {
        const { calls } = start();

        press('g');
        press('e');
        press('g');
        press('d');

        expect(calls.visit).toHaveBeenCalledTimes(2);
        expect(calls.visit).toHaveBeenLastCalledWith(TARGETS[0]);
    });

    it('is not completed by a letter typed with Shift', () => {
        const { calls } = start();

        press('g');
        press('E', { shiftKey: true });

        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('survives Shift being pressed between the two keys', () => {
        const { calls } = start();

        press('g');
        press('Shift', { shiftKey: true });
        press('e');

        expect(calls.visit).toHaveBeenCalledOnce();
    });

    it('is dropped when focus moves into a field before the second key', () => {
        const { calls } = start();
        const input = mount('<input>') as HTMLInputElement;

        press('g');
        press('e', {}, input);
        press('e');

        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('hands an external entry to the caller as external', () => {
        const { calls } = start();

        press('g');
        press('q');

        expect(calls.visit).toHaveBeenCalledWith(
            expect.objectContaining({ url: '/horizon', external: true }),
        );
    });
});

describe('silence', () => {
    const fields: [string, string][] = [
        ['an input', '<input type="text">'],
        ['a search input', '<input type="search">'],
        ['a checkbox', '<input type="checkbox">'],
        ['a textarea', '<textarea></textarea>'],
        ['a select', '<select><option>a</option></select>'],
        ['a contenteditable', '<div contenteditable="true"></div>'],
        ['an empty contenteditable', '<div contenteditable=""></div>'],
        [
            'a child of a contenteditable',
            '<div contenteditable="true"><span id="in">x</span></div>',
        ],
        ['an ARIA textbox', '<div role="textbox" tabindex="0"></div>'],
        ['an ARIA combobox', '<div role="combobox" tabindex="0"></div>'],
        [
            'an item of an open menu (it has type-ahead)',
            '<div role="menu"><div id="in" role="menuitem" tabindex="0"></div></div>',
        ],
        [
            'an option of a list box (it has type-ahead)',
            '<div role="listbox"><div id="in" role="option" tabindex="0"></div></div>',
        ],
    ];

    it.each(fields)('stays silent in %s', (_name, html) => {
        const { calls } = start();
        const root = mount(html);
        const target = root.querySelector('#in') ?? root;

        for (const key of ['s', '/', '?', 'g']) {
            expect(press(key, {}, target).defaultPrevented).toBe(false);
        }

        press('e', {}, target);

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.openHelp).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('is not silenced by a contenteditable that says false', () => {
        const { calls } = start();
        const element = mount('<div contenteditable="false"></div>');

        press('s', {}, element);

        expect(calls.focusSearch).toHaveBeenCalledOnce();
    });

    it('speaks on a button or a link, which have no use for letters', () => {
        const { calls } = start();

        press('s', {}, mount('<button>x</button>'));
        press('s', {}, mount('<a href="/x">x</a>'));

        expect(calls.focusSearch).toHaveBeenCalledTimes(2);
    });

    it.each([
        ['an ARIA dialog', '<div role="dialog"></div>'],
        ['an alert dialog', '<div role="alertdialog"></div>'],
        ['a native dialog', '<dialog open></dialog>'],
    ])('stays silent while %s is open, wherever focus is', (_name, html) => {
        const { calls } = start();

        mount(html);

        for (const key of ['s', '/', '?', 'g']) {
            press(key);
        }

        press('e');

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.openHelp).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('speaks again once the dialog is gone', () => {
        const { calls } = start();
        const dialog = mount('<div role="dialog"></div>');

        press('s');
        dialog.remove();
        press('s');

        expect(calls.focusSearch).toHaveBeenCalledOnce();
    });

    it('closes a g that was waiting when a dialog opens', () => {
        const { calls } = start();

        press('g');
        mount('<div role="dialog"></div>').remove();
        const dialog = mount('<div role="dialog"></div>');
        press('e');
        dialog.remove();
        press('e');

        expect(calls.visit).not.toHaveBeenCalled();
    });

    it.each([
        ['Ctrl', { ctrlKey: true }],
        ['Alt', { altKey: true }],
        ['Meta', { metaKey: true }],
        ['Ctrl+Alt without AltGr', { ctrlKey: true, altKey: true }],
    ])('stays silent with %s held', (_name, modifier) => {
        const { calls } = start();

        for (const key of ['s', '/', '?', 'g', 'e']) {
            expect(press(key, modifier).defaultPrevented).toBe(false);
        }

        press('g');
        press('e', modifier);

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.openHelp).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('leaves the sidebar toggle Ctrl/Cmd+B alone', () => {
        const { calls } = start();

        expect(press('b', { ctrlKey: true }).defaultPrevented).toBe(false);
        expect(press('b', { metaKey: true }).defaultPrevented).toBe(false);
        expect(calls.openPalette).not.toHaveBeenCalled();
    });

    it('stays silent while an input method composes', () => {
        const { calls } = start();

        press('s', { isComposing: true });
        press('g', { isComposing: true });
        press('e');
        // Browsers report keyCode 229 while composing, on keydown too.
        press('s', { keyCode: 229 });

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('stays silent where a page owns its plain keys, like the seat plan editor', () => {
        const { calls, state } = start();

        state.suppressed = true;

        for (const key of ['s', '/', '?', 'g', 'v', 'l', 't', 'd', 'r', ' ']) {
            expect(press(key).defaultPrevented).toBe(false);
        }

        press('g');
        press('s');

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
        expect(calls.openHelp).not.toHaveBeenCalled();
    });

    it('ignores an event something else already handled', () => {
        const { calls } = start();
        const stop = (event: Event) => event.preventDefault();

        document.body.addEventListener('keydown', stop, { once: true });
        press('s');

        expect(calls.focusSearch).not.toHaveBeenCalled();
    });
});

describe('the off switch', () => {
    it('silences every plain key', () => {
        const { calls } = start({ plainKeys: false });

        for (const key of ['s', '/', '?', 'g']) {
            expect(press(key).defaultPrevented).toBe(false);
        }

        press('g');
        press('e');

        expect(calls.focusSearch).not.toHaveBeenCalled();
        expect(calls.openHelp).not.toHaveBeenCalled();
        expect(calls.visit).not.toHaveBeenCalled();
    });

    it('keeps Ctrl+K working (WCAG 2.1.4)', () => {
        const { calls } = start({ plainKeys: false });

        press('k', { ctrlKey: true });

        expect(calls.openPalette).toHaveBeenCalledOnce();
    });

    it('takes effect without a reload when the setting flips', () => {
        const { calls, state } = start({ plainKeys: false });

        press('s');
        state.plainKeys = true;
        press('s');

        expect(calls.focusSearch).toHaveBeenCalledOnce();
    });
});

describe('Ctrl/Cmd+K', () => {
    it('opens the palette with Ctrl off a Mac', () => {
        const { calls } = start();
        const event = press('k', { ctrlKey: true });

        expect(calls.openPalette).toHaveBeenCalledOnce();
        // The browser's own Ctrl+K (a search bar in Firefox and Chrome) is held back.
        expect(event.defaultPrevented).toBe(true);
    });

    it('accepts a capital K, as with Caps Lock', () => {
        const { calls } = start();

        press('K', { ctrlKey: true });

        expect(calls.openPalette).toHaveBeenCalledOnce();
    });

    it('opens the palette with Cmd on a Mac', () => {
        const { calls } = start({ isMac: true });

        press('k', { metaKey: true });

        expect(calls.openPalette).toHaveBeenCalledOnce();
    });

    it('does not take Ctrl+K on a Mac, where it deletes to the end of the line', () => {
        const { calls } = start({ isMac: true });
        const input = mount('<input>') as HTMLInputElement;
        const event = press('k', { ctrlKey: true }, input);

        expect(calls.openPalette).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('does not take Cmd+K off a Mac', () => {
        const { calls } = start({ isMac: false });

        press('k', { metaKey: true });

        expect(calls.openPalette).not.toHaveBeenCalled();
    });

    it('works in a field, like GitHub', () => {
        const { calls } = start();

        press('k', { ctrlKey: true }, mount('<textarea></textarea>'));

        expect(calls.openPalette).toHaveBeenCalledOnce();
    });

    it('works where a page owns its plain keys', () => {
        const { calls, state } = start();

        state.suppressed = true;
        press('k', { ctrlKey: true });

        expect(calls.openPalette).toHaveBeenCalledOnce();
    });

    it('does not stack on top of another open dialog, nor reopen itself', () => {
        const { calls } = start();

        mount('<div role="dialog"></div>');
        const event = press('k', { ctrlKey: true });

        expect(calls.openPalette).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(true);
    });

    it('ignores Ctrl+Shift+K and Ctrl+Alt+K', () => {
        const { calls } = start();

        press('k', { ctrlKey: true, shiftKey: true });
        press('k', { ctrlKey: true, altKey: true });
        press('k');

        expect(calls.openPalette).not.toHaveBeenCalled();
    });

    it('stays out of an input method', () => {
        const { calls } = start();

        press('k', { ctrlKey: true, isComposing: true });

        expect(calls.openPalette).not.toHaveBeenCalled();
    });
});

describe('isTypingTarget', () => {
    it('is false for no target, the document and the window', () => {
        expect(isTypingTarget(null)).toBe(false);
        expect(isTypingTarget(document)).toBe(false);
        expect(isTypingTarget(window)).toBe(false);
    });
});

describe('isMacPlatform', () => {
    it.each([
        ['MacIntel', true],
        ['iPhone', true],
        ['iPad', true],
        ['Win32', false],
        ['Linux x86_64', false],
    ])('reads %s', (platform, expected) => {
        expect(isMacPlatform({ platform, userAgent: '' })).toBe(expected);
    });

    it('falls back to the user agent when the platform is empty', () => {
        expect(
            isMacPlatform({
                platform: '',
                userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15)',
            }),
        ).toBe(true);
    });
});
