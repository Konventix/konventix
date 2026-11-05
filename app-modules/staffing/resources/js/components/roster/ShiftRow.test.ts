// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string) => key,
}));
vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('@/routes/admin/events/staffing/shifts', () => ({
    cancel: () => ({ url: '/cancel' }),
    publish: () => ({ url: '/publish' }),
}));

import ShiftRow from './ShiftRow.vue';

type Shift = Konventix.Staffing.Data.RosterShiftData;

const roster = {
    event: { id: 'e1', timezone: 'Europe/Berlin', days: [] },
    teams: [{ id: 't1', name: 'Turnier-Orga', requiresApproval: false }],
    can: {},
} as never;

const shift = (over: Partial<Shift> = {}): Shift => ({
    id: 's1',
    teamId: 't1',
    title: 'Turnier-Orga Nacht/Morgen Samstag',
    startsAt: '2026-11-20T12:00:00+01:00',
    endsAt: '2026-11-20T17:00:00+01:00',
    dayId: 'd1',
    state: 'published',
    version: 1,
    filled: 1,
    required: 4,
    coverage: 'gap',
    roles: [],
    ...over,
});

function mountRow(over: Partial<Shift> = {}) {
    return mount(ShiftRow, {
        props: { shift: shift(over), roster },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { ShiftPanel: { template: '<p data-test="panel" />' } },
        },
    });
}

describe('ShiftRow summary (#674)', () => {
    it('words a published shift by its coverage, with the filled count', () => {
        const wrapper = mountRow();

        expect(wrapper.text()).toContain('Gap');
        expect(wrapper.text()).toContain('1 / 4');
        expect(wrapper.text()).not.toContain('Draft');
        expect(wrapper.text()).toContain('Turnier-Orga');
    });

    it.each([
        ['full', 'Fully staffed'],
        ['pending', 'Requests pending'],
        ['gap', 'Gap'],
    ] as const)('says %s in words', (coverage, label) => {
        expect(mountRow({ coverage }).text()).toContain(label);
    });

    it.each([
        ['draft', 'draft', 'Draft'],
        ['cancelled', 'cancelled', 'Cancelled'],
    ] as const)(
        'shows a %s shift as a state badge',
        (state, coverage, label) => {
            const text = mountRow({ state, coverage }).text();

            expect(text).toContain(label);
            // A draft or cancelled shift has no coverage word beside its badge.
            expect(text).not.toContain('Gap');
        },
    );

    it('still marks a night shift that ends after midnight with +1', () => {
        const wrapper = mountRow({
            startsAt: '2026-11-21T22:00:00+01:00',
            endsAt: '2026-11-22T06:00:00+01:00',
        });

        expect(wrapper.text()).toContain('22:00');
        expect(wrapper.text()).toContain('06:00 +1');
        expect(mountRow().text()).not.toContain('+1 ');
    });
});

describe('ShiftRow expanding (#674)', () => {
    it('is one button of at least 44 px that holds the whole summary', () => {
        const wrapper = mountRow();
        const button = wrapper.get('button');

        expect(button.classes()).toContain('min-h-11');
        expect(button.classes()).toContain('w-full');
        expect(button.text()).toContain('Turnier-Orga Nacht/Morgen Samstag');
        expect(button.text()).toContain('Gap');
        expect(button.find('svg').exists()).toBe(true);
        expect(wrapper.findAll('button')).toHaveLength(1);
    });

    it('expands the panel on a tap and says so to assistive technology', async () => {
        const wrapper = mountRow();
        const button = wrapper.get('button');

        expect(button.attributes('aria-expanded')).toBe('false');
        expect(wrapper.find('[data-test="panel"]').exists()).toBe(false);

        await button.trigger('click');

        expect(button.attributes('aria-expanded')).toBe('true');
        expect(button.attributes('aria-controls')).toBe('shift-panel-s1');
        expect(wrapper.find('#shift-panel-s1').exists()).toBe(true);

        await button.trigger('click');

        expect(wrapper.find('[data-test="panel"]').exists()).toBe(false);
    });

    it('stacks title above the facts on a phone and keeps the chevron in its own column', () => {
        const wrapper = mountRow();
        const classes = wrapper.get('button').classes();

        expect(classes).toContain('grid');
        expect(classes).toContain('lg:flex');
        expect(wrapper.get('svg').classes()).toContain('col-start-2');
    });
});
