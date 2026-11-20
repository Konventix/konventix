// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn() },
    Link: {
        name: 'InertiaLink',
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));
vi.mock('@/routes/admin/faq/entries', () => {
    const route = (id: string) => ({ url: `/admin/faq/entries/${id}` });

    return {
        create: (id: string) => ({
            url: `/admin/faq/categories/${id}/entries/create`,
        }),
        edit: route,
        order: route,
        publish: route,
        unpublish: route,
    };
});
vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

import FaqCategoryQuestionsCard from './FaqCategoryQuestionsCard.vue';

const rows = [
    {
        id: 'e1',
        question: 'Erste',
        visibility: 'public',
        published: true,
    },
];

describe('FaqCategoryQuestionsCard', () => {
    it('renders the new-question button as a real link when the category already has questions', () => {
        const list = {
            ids: ref(['e1']),
            rows: ref(rows),
            dirty: ref(false),
            indexOf: () => 0,
            up: vi.fn(),
            down: vi.fn(),
        };
        const wrapper = mount(FaqCategoryQuestionsCard, {
            props: {
                category: { id: 'c1' } as never,
                list: list as never,
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { DataTable: true },
            },
        });

        const link = wrapper
            .findAll('a')
            .find((a) => a.text().includes('New question'));

        expect(link).toBeDefined();
        expect(link?.attributes('href')).toContain('/entries/create');
    });
});
