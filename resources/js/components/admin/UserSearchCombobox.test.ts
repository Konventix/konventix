// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import UserSearchCombobox from './UserSearchCombobox.vue';

vi.mock('@/routes/admin/roles', () => ({
    users: ({ query }: { query: { q: string } }) => ({
        url: `/admin/roles/users?q=${encodeURIComponent(query.q)}`,
    }),
}));

/**
 * The search text lives on `ComboboxInput` in reka-ui v2. Bound to the root as
 * `v-model:search-term`, it was silently dropped: typing never reached the
 * component and no search went out (escalation stages, role assignment,
 * coupon recipients, seat placing).
 */
describe('UserSearchCombobox', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('searches for what is typed into the input', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn<typeof fetch>(
            async () =>
                new Response(
                    JSON.stringify({
                        users: [
                            {
                                id: '01hit',
                                name: 'Markus Kohn',
                                email: 'markus@example.test',
                                username: 'markus',
                            },
                        ],
                    }),
                    { status: 200 },
                ),
        );
        vi.stubGlobal('fetch', fetchMock);
        Element.prototype.scrollIntoView = vi.fn();
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );

        const wrapper = mount(UserSearchCombobox, {
            props: { id: 'who', modelValue: '' },
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });

        await wrapper.get('input#who').setValue('Markus');
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0]?.[0])).toBe(
            '/admin/roles/users?q=Markus',
        );
        expect(document.body.textContent).toContain('markus@example.test');

        wrapper.unmount();
    });

    it('shows the username next to the email', async () => {
        vi.useFakeTimers();
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(
                async () =>
                    new Response(
                        JSON.stringify({
                            users: [
                                {
                                    id: '01hit',
                                    name: 'Markus Kohn',
                                    email: 'markus@example.test',
                                    username: 'markus',
                                },
                            ],
                        }),
                        { status: 200 },
                    ),
            ),
        );
        Element.prototype.scrollIntoView = vi.fn();
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );

        const wrapper = mount(UserSearchCombobox, {
            props: { id: 'who', modelValue: '' },
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });

        await wrapper.get('input#who').setValue('Markus');
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();

        expect(document.body.textContent).toContain('@markus');

        wrapper.unmount();
    });

    async function pickMarkus(props: Record<string, unknown> = {}) {
        vi.useFakeTimers();
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(
                async () =>
                    new Response(
                        JSON.stringify({
                            users: [
                                {
                                    id: '01hit',
                                    name: 'Markus Kohn',
                                    email: 'markus@example.test',
                                    username: 'markus',
                                },
                            ],
                        }),
                        { status: 200 },
                    ),
            ),
        );
        Element.prototype.scrollIntoView = vi.fn();
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );

        const wrapper = mount(UserSearchCombobox, {
            props: { id: 'who', modelValue: '', ...props },
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });
        const input = wrapper.get('input#who');

        await input.setValue('Markus');
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();

        const option = Array.from(
            document.body.querySelectorAll<HTMLElement>('[role="option"]'),
        ).find((node) => node.textContent?.includes('@markus'));

        expect(option).toBeDefined();
        option?.click();
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();

        return { wrapper, input: input.element as HTMLInputElement };
    }

    it('empties the field after a pick when clearOnPick is set', async () => {
        const { wrapper, input } = await pickMarkus({ clearOnPick: true });

        expect(wrapper.emitted('pick')).toHaveLength(1);
        expect(input.value).toBe('');
        // Clearing is not an edit: no stray empty model value goes out.
        expect(wrapper.emitted('update:modelValue')).toEqual([['01hit']]);

        wrapper.unmount();
    });

    it('keeps the picked name without clearOnPick', async () => {
        const { wrapper, input } = await pickMarkus();

        expect(wrapper.emitted('pick')).toHaveLength(1);
        expect(input.value).toBe('Markus Kohn');

        wrapper.unmount();
    });

    it('no combobox binds the search text to the root', () => {
        // Read raw (as `toasterOffset.test.ts` does): every component, shell
        // and modules alike.
        const sources = import.meta.glob<string>(
            ['/resources/js/**/*.vue', '/app-modules/*/resources/js/**/*.vue'],
            { query: '?raw', import: 'default', eager: true },
        );
        const offenders = Object.entries(sources)
            .filter(([, source]) => source.includes('v-model:search-term'))
            .map(([path]) => path);

        expect(Object.keys(sources).length).toBeGreaterThan(100);
        expect(offenders).toEqual([]);
    });
});
