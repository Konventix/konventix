// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({
    props: {} as Record<string, unknown>,
    post: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: state.props }),
    router: { post: state.post },
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

vi.mock('@/routes/consents/notice', () => ({
    dismiss: () => ({ url: '/consents/notice/dismiss', method: 'post' }),
}));

import ConsentNotice from './ConsentNotice.vue';

function mountNotice() {
    return mount(ConsentNotice, {
        global: {
            mocks: {
                $t: (k: string, r?: Record<string, string>) =>
                    k.replace(/:(\w+)/g, (_, n) => r?.[n] ?? ''),
            },
        },
    });
}

describe('ConsentNotice', () => {
    beforeEach(() => {
        state.post.mockReset();
        state.props = {};
    });

    it('renders nothing without the shared prop', () => {
        expect(mountNotice().find('[role="status"]').exists()).toBe(false);
    });

    it('names the texts, links to the consent page and posts the dismissal', async () => {
        state.props = {
            consentNotice: { titles: ['Privacy'], url: '/policies-required' },
        };
        const wrapper = mountNotice();

        expect(wrapper.get('[role="status"]').text()).toContain(
            'Please read and confirm: Privacy',
        );
        expect(wrapper.get('a').attributes('href')).toBe('/policies-required');

        await wrapper.get('button').trigger('click');

        expect(state.post).toHaveBeenCalledWith(
            '/consents/notice/dismiss',
            {},
            expect.anything(),
        );
    });

    it('draws the agree button in the banner colours inverted, not on the page background', () => {
        state.props = {
            consentNotice: { titles: ['Privacy'], url: '/policies-required' },
        };
        const classes = mountNotice().get('a').classes();

        expect(classes).toContain('bg-warning-contrast');
        expect(classes).toContain('text-warning');
        expect(classes).not.toContain('bg-background');
    });
});
