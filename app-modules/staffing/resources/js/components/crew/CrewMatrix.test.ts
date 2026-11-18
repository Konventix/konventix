// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const put = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { put: (...args: unknown[]) => put(...args), delete: vi.fn() },
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => vi.fn(),
}));
vi.mock('@/routes/admin/events/staffing/crew', () => ({
    destroy: () => ({ url: '/destroy' }),
}));
vi.mock('@/routes/admin/events/staffing/crew/seat', () => ({
    update: (args: { event: string; member: string }) => ({
        url: `/e/${args.event}/crew/${args.member}/seat`,
    }),
}));

import CrewMatrix from './CrewMatrix.vue';

const row = (id: string, seat: string | null = null) => ({
    id,
    userId: `u-${id}`,
    displayName: `Person ${id}`,
    username: null,
    addedManually: true,
    shiftCount: 0,
    cells: [],
    seatResourceTypeId: seat,
});

function mountMatrix(
    props: Record<string, unknown> = {},
    rows = [row('a'), row('b', 'c1')],
) {
    return mount(CrewMatrix, {
        props: {
            eventId: 'e1',
            teams: [],
            rows,
            canManageCrew: true,
            seatCategories: [
                { id: 'c1', name: 'orga' },
                { id: 'c2', name: 'lounge' },
            ],
            selected: [],
            ...props,
        } as never,
        global: {
            mocks: {
                $t: (k: string, r?: Record<string, string>) =>
                    k.replace(/:(\w+)/g, (_, n) => r?.[n] ?? ''),
                $tChoice: (k: string) => k,
            },
        },
    });
}

describe('CrewMatrix seats (#803)', () => {
    beforeEach(() => put.mockReset());

    it('shows a seat select per person with the categories and the current seat', () => {
        const wrapper = mountMatrix();
        const select = wrapper.get('[data-test="crew-seat-b"]');

        expect(select.findAll('option').map((option) => option.text())).toEqual(
            ['No seat', 'orga', 'lounge'],
        );
        expect((select.element as HTMLSelectElement).value).toBe('c1');
        expect(
            (
                wrapper.get('[data-test="crew-seat-a"]')
                    .element as HTMLSelectElement
            ).value,
        ).toBe('');
    });

    it('puts the chosen category, and null for none', async () => {
        const wrapper = mountMatrix();

        await wrapper.get('[data-test="crew-seat-a"]').setValue('c2');
        expect(put).toHaveBeenCalledWith(
            '/e/e1/crew/a/seat',
            { resourceTypeId: 'c2' },
            { preserveScroll: true },
        );

        await wrapper.get('[data-test="crew-seat-b"]').setValue('');
        expect(put).toHaveBeenLastCalledWith(
            '/e/e1/crew/b/seat',
            { resourceTypeId: null },
            { preserveScroll: true },
        );
    });

    it('has no seat column without categories, and no selects for a reader', () => {
        expect(
            mountMatrix({ seatCategories: [] }, [row('a')])
                .find('[data-test="crew-seat-a"]')
                .exists(),
        ).toBe(false);

        const reader = mountMatrix({ canManageCrew: false });

        expect(reader.find('[data-test="crew-seat-a"]').exists()).toBe(false);
        expect(reader.text()).toContain('orga');
    });

    it('names a category that is gone instead of showing none', () => {
        const wrapper = mountMatrix({}, [row('a', 'gone')]);

        expect(wrapper.get('[data-test="crew-seat-a"]').text()).toContain(
            'Category removed',
        );
    });

    it('reports the selection of a row and of everyone', async () => {
        const wrapper = mountMatrix();

        await wrapper.get('[data-test="crew-select-a"]').trigger('click');
        await wrapper.get('[data-test="crew-select-all"]').trigger('click');

        expect(wrapper.emitted('toggle')?.[0]).toEqual(['a', true]);
        expect(wrapper.emitted('toggleAll')?.[0]).toEqual([true]);
    });
});
