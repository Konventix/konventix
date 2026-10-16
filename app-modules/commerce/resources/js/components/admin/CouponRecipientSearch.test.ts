// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import CouponRecipientSearch from './CouponRecipientSearch.vue';

vi.mock('@/routes/admin/coupons', () => ({
    users: (_coupon: string, { query }: { query: { q: string } }) => ({
        url: `/admin/coupons/users?q=${encodeURIComponent(query.q)}`,
    }),
}));

/**
 * The root takes no model value: a pick must still leave the field empty
 * ("add to a list" caller), not show the picked name.
 */
describe('CouponRecipientSearch', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('empties the field after a pick and emits the hit', async () => {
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

        const wrapper = mount(CouponRecipientSearch, {
            props: { id: 'who', couponId: 'c1' },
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

        expect(wrapper.emitted('pick')).toHaveLength(1);
        expect((input.element as HTMLInputElement).value).toBe('');

        wrapper.unmount();
    });
});
