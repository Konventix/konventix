// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { useSearchPalette } from '@/composables/useSearchPalette';
import SearchPalette from './SearchPalette.vue';

const visit = vi.fn();
const consoleState = vi.hoisted(() => ({ shortcuts: true }));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        visit: (...args: unknown[]) => visit(...args),
        on: () => () => {},
    },
    usePage: () => ({
        props: {
            admin: {
                get shortcuts() {
                    return consoleState.shortcuts;
                },
                navigation: [
                    {
                        module: 'commerce',
                        group: 'commerce',
                        label: 'Orders',
                        labelSource: 'Orders',
                        url: '/admin/orders',
                        icon: null,
                        order: 1,
                        external: false,
                        badge: null,
                        shortcut: 'o',
                    },
                ],
                selection: null,
            },
        },
    }),
}));

vi.mock('@/routes/admin/search', () => ({
    results: ({ query }: { query: Record<string, unknown> }) => ({
        url: `/admin/search/results?${new URLSearchParams(
            Object.entries(query).flatMap(([key, value]) =>
                Array.isArray(value)
                    ? value.map((item) => [`${key}[]`, String(item)])
                    : [[key, String(value)]],
            ),
        ).toString()}`,
    }),
    index: ({ query }: { query: Record<string, unknown> }) => ({
        url: `/admin/search?q=${encodeURIComponent(String(query.q))}&scope=${String(query.scope)}`,
    }),
}));

type Row = {
    id: string;
    type: string;
    typeLabel: string;
    title: string;
    subtitle: string | null;
    url: string;
    badge: string | null;
    badgeState: string | null;
    snippet: string | null;
    personal: boolean;
    exact: boolean;
};

function row(id: string, title: string, extra: Partial<Row> = {}): Row {
    return {
        id,
        type: 'account',
        typeLabel: 'Users',
        title,
        subtitle: null,
        url: `/admin/users/${id}/edit`,
        badge: null,
        badgeState: null,
        snippet: null,
        personal: true,
        exact: false,
        ...extra,
    };
}

function answer(
    term: string,
    rows: Row[],
    extra: Record<string, unknown> = {},
) {
    const byType = new Map<string, Row[]>();

    rows.forEach((item) =>
        byType.set(item.type, [...(byType.get(item.type) ?? []), item]),
    );

    return {
        term,
        scope: 'all',
        tooShort: false,
        incomplete: false,
        total: rows.length,
        groups: Array.from(byType.entries()).map(([type, results]) => ({
            type,
            label: results[0].typeLabel,
            count: results.length,
            capped: false,
            results,
        })),
        ...extra,
    };
}

const json = (body: unknown, status = 200) =>
    new Response(JSON.stringify(body), { status });

let wrapper: VueWrapper | null = null;

function mountPalette() {
    // The palette lives in a layout in the app; here it is mounted bare.
    wrapper = mount(
        defineComponent({ render: () => h('div', [h(SearchPalette)]) }),
        {
            attachTo: document.body,
            global: {
                mocks: {
                    $t: (key: string, params?: Record<string, string>) =>
                        Object.entries(params ?? {}).reduce(
                            (text, [name, value]) =>
                                text.replace(`:${name}`, value),
                            key,
                        ),
                },
            },
        },
    );
}

const q = (selector: string) =>
    document.body.querySelector<HTMLElement>(selector);
const all = (selector: string) =>
    Array.from(document.body.querySelectorAll<HTMLElement>(selector));

async function type(text: string) {
    const input = q('[data-test=search-input]') as HTMLInputElement;

    input.value = text;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();
}

function key(
    name: string,
    target: Element | null = q('[data-test=search-input]'),
) {
    target?.dispatchEvent(
        new KeyboardEvent('keydown', {
            key: name,
            bubbles: true,
            cancelable: true,
        }),
    );
}

describe('SearchPalette', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        visit.mockReset();
        Element.prototype.scrollIntoView = vi.fn();
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        useSearchPalette().close();
        vi.unstubAllGlobals();
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('sends nothing for one character, and searches 300 ms after typing stops', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            json(answer('mara', [row('1', 'Mara Lindqvist')])),
        );
        vi.stubGlobal('fetch', fetchMock);
        useSearchPalette().open();
        mountPalette();
        await flushPromises();

        await type('m');
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();
        expect(q('[data-test=search-hint]')).not.toBeNull();

        await type('ma');
        await type('mar');
        await vi.advanceTimersByTimeAsync(299);
        expect(fetchMock).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0][0])).toBe(
            '/admin/search/results?q=mar&scope=all',
        );
        expect(document.body.textContent).toContain('Mara Lindqvist');
    });

    it('applies only the latest answer when an older one arrives later', async () => {
        const pending: Array<(response: Response) => void> = [];
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(
                () => new Promise<Response>((resolve) => pending.push(resolve)),
            ),
        );
        useSearchPalette().open();
        mountPalette();
        await flushPromises();

        await type('old');
        await vi.advanceTimersByTimeAsync(300);
        await type('newer');
        await vi.advanceTimersByTimeAsync(300);
        expect(pending).toHaveLength(2);

        pending[1](json(answer('newer', [row('2', 'Newer Person')])));
        await flushPromises();
        pending[0](json(answer('old', [row('1', 'Older Person')])));
        await flushPromises();

        expect(document.body.textContent).toContain('Newer Person');
        expect(document.body.textContent).not.toContain('Older Person');
    });

    it('searches at once for the term it is opened with, and opens the highlighted hit with Enter', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            json(
                answer('mara', [
                    row('1', 'Mara Lindqvist'),
                    row('2', 'Marek Novak'),
                ]),
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
        useSearchPalette().open('mara');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(0);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);

        // The first hit is highlighted, so Enter opens it.
        await vi.advanceTimersByTimeAsync(10);
        key('Enter');
        expect(visit).toHaveBeenCalledWith('/admin/users/1/edit');
    });

    it('searches at once on Enter instead of opening a row of an older answer', async () => {
        const fetchMock = vi.fn<typeof fetch>(async (input) =>
            json(
                answer(String(input).includes('q=mara') ? 'mara' : 'mar', [
                    row(
                        '1',
                        String(input).includes('q=mara')
                            ? 'Mara Lindqvist'
                            : 'Mar Old',
                    ),
                ]),
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
        useSearchPalette().open('mar');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // The answer for "mar" is on screen and highlighted; more text is typed
        // and Enter follows before the pause has run out.
        await type('mara');
        key('Enter');
        await flushPromises();

        expect(visit).not.toHaveBeenCalled();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(String(fetchMock.mock.calls[1][0])).toContain('q=mara');
        expect(document.body.textContent).toContain('Mara Lindqvist');
    });

    it('moves through the hits with the arrow keys', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () =>
                json(
                    answer('mar', [
                        row('1', 'Mara Lindqvist'),
                        row('2', 'Marek Novak'),
                    ]),
                ),
            ),
        );
        useSearchPalette().open('mar');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);
        await flushPromises();

        key('ArrowDown');
        await nextTick();
        const highlighted = () =>
            all('[data-test=result][data-highlighted]').map(
                (el) => el.textContent,
            );

        expect(highlighted().join()).toContain('Marek Novak');

        key('ArrowUp');
        await nextTick();
        expect(highlighted().join()).toContain('Mara Lindqvist');

        key('ArrowDown');
        key('Enter');
        expect(visit).toHaveBeenCalledWith('/admin/users/2/edit');
    });

    it('puts an exact hit on top and shows the menu as its own group', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () =>
                json(
                    answer('orders', [
                        row('o1', 'Order …AAAA', {
                            type: 'order',
                            typeLabel: 'Orders',
                        }),
                        row('o2', 'Order …K7F2', {
                            type: 'order',
                            typeLabel: 'Orders',
                            exact: true,
                        }),
                    ]),
                ),
            ),
        );
        useSearchPalette().open('orders');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);
        await flushPromises();

        const order = all(
            '[data-test=group-exact], [data-test=group-menu], [data-test=group-order]',
        ).map((el) => el.dataset.test);

        expect(order).toEqual(['group-exact', 'group-menu', 'group-order']);
        expect(q('[data-test=group-exact]')?.textContent).toContain('K7F2');
        expect(q('[data-test=group-menu]')?.textContent).toContain('Orders');
        // The exact hit is listed once, not again in its group.
        expect(q('[data-test=group-order]')?.textContent).not.toContain('K7F2');
    });

    it('shows the g key beside a menu entry that has one (D-SRC-12)', async () => {
        consoleState.shortcuts = true;
        useSearchPalette().open('orders');
        mountPalette();
        await flushPromises();

        expect(q('[data-test=menu-hit-shortcut]')?.textContent).toBe('g o');
    });

    it('hides the g key when the account switched plain keys off (D-SRC-13)', async () => {
        consoleState.shortcuts = false;
        useSearchPalette().open('orders');
        mountPalette();
        await flushPromises();

        expect(q('[data-test=menu-hit]')?.textContent).toContain('Orders');
        expect(q('[data-test=menu-hit-shortcut]')).toBeNull();
        consoleState.shortcuts = true;
    });

    it('says the search failed, keeps the term and searches again on retry', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(json({ message: 'boom' }, 500))
            .mockResolvedValueOnce(
                json(answer('mara', [row('1', 'Mara Lindqvist')])),
            );
        vi.stubGlobal('fetch', fetchMock);
        useSearchPalette().open('mara');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);
        await flushPromises();

        expect(q('[data-test=search-error]')?.textContent).toContain(
            'The search failed',
        );
        expect((q('[data-test=search-input]') as HTMLInputElement).value).toBe(
            'mara',
        );

        q('[data-test=search-retry]')?.click();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(q('[data-test=search-error]')).toBeNull();
        expect(document.body.textContent).toContain('Mara Lindqvist');
    });

    it('says nothing was found and what to do', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () => json(answer('zzzz', []))),
        );
        useSearchPalette().open('zzzz');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);
        await flushPromises();

        expect(q('[data-test=search-empty]')?.textContent).toContain(
            'Nothing found for “zzzz”.',
        );
        expect(q('[data-test=search-empty]')?.textContent).toContain(
            'Check the spelling',
        );
    });

    it('closes on Escape and gives focus back to where it was opened from', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () => json(answer('x', []))),
        );
        const field = document.createElement('input');
        document.body.appendChild(field);
        field.focus();

        useSearchPalette().open();
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);

        expect(q('[data-test=search-palette]')).not.toBeNull();

        key('Escape', q('[data-test=search-palette]'));
        await flushPromises();
        await vi.advanceTimersByTimeAsync(500);
        await flushPromises();

        expect(q('[data-test=search-palette]')).toBeNull();
        expect(document.activeElement).toBe(field);
    });

    it('opens the same search as a page', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () =>
                json(answer('mara', [row('1', 'Mara Lindqvist')])),
            ),
        );
        useSearchPalette().open('mara');
        mountPalette();
        await flushPromises();
        await vi.advanceTimersByTimeAsync(10);
        await flushPromises();

        q('[data-test=search-open-page]')?.click();

        expect(visit).toHaveBeenCalledWith('/admin/search?q=mara&scope=all');
    });
});
