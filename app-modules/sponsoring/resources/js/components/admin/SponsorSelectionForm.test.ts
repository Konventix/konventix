// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import SponsorSelectionForm from './SponsorSelectionForm.vue';

const put = vi.fn();
let transformed: ((data: { sponsorIds: string[] }) => unknown) | null = null;

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: { sponsorIds: string[] }) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            isDirty: false,
            transform(callback: typeof transformed) {
                transformed = callback;

                return form;
            },
            put(url: string, options: unknown) {
                put(
                    url,
                    transformed?.({ sponsorIds: form.sponsorIds }),
                    options,
                );
            },
        });

        return form;
    },
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: () => ({ allowNavigation: () => undefined }),
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const option = (id: string, name: string, active = true) => ({
    id,
    name,
    active,
    logoUrl: null,
});

function mountForm() {
    return mount(SponsorSelectionForm, {
        props: {
            selected: [option('a', 'Alpha'), option('z', 'Zulu')],
            available: [option('m', 'Mike')],
            hasEnded: false,
            submitUrl: '/admin/competitions/c1/sponsors',
            orderHint: 'Shown in this order.',
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_, name) => replace?.[name] ?? ''),
            },
        },
    });
}

const names = (wrapper: ReturnType<typeof mountForm>) =>
    wrapper.findAll('ol li').map((li) => li.find('.font-medium').text());

const button = (wrapper: ReturnType<typeof mountForm>, label: string) =>
    wrapper.find(`button[aria-label="${label}"]`);

describe('SponsorSelectionForm', () => {
    beforeEach(() => {
        put.mockClear();
    });

    it('renders the chosen sponsors in order, the others, and the order hint', () => {
        const wrapper = mountForm();

        expect(names(wrapper)).toEqual(['Alpha', 'Zulu']);
        expect(wrapper.findAll('ul li').map((li) => li.text())).toEqual([
            expect.stringContaining('Mike'),
        ]);
        expect(wrapper.text()).toContain('Shown in this order.');
    });

    it('adds, reorders and removes, and saves the resulting order to the submit url', async () => {
        const wrapper = mountForm();

        await button(wrapper, 'Add Mike').trigger('click');
        expect(names(wrapper)).toEqual(['Alpha', 'Zulu', 'Mike']);

        await button(wrapper, 'Move Mike up').trigger('click');
        expect(names(wrapper)).toEqual(['Alpha', 'Mike', 'Zulu']);

        await button(wrapper, 'Move Alpha down').trigger('click');
        expect(names(wrapper)).toEqual(['Mike', 'Alpha', 'Zulu']);

        await button(wrapper, 'Remove Zulu').trigger('click');
        expect(names(wrapper)).toEqual(['Mike', 'Alpha']);
        expect(wrapper.findAll('ul li')).toHaveLength(1);

        await wrapper.find('form').trigger('submit');

        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0][0]).toBe('/admin/competitions/c1/sponsors');
        expect(put.mock.calls[0][1]).toMatchObject({ sponsorIds: ['m', 'a'] });
    });
});
