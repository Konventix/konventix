// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { category, hall } from './__fixtures__/orientationPlan';
import PlanListView from './PlanListView.vue';

/**
 * The list of places (design §7.4) in its two shapes: the picker's, one
 * button per place, and — without a claim — the public seat plan's
 * read-only list (D-RES-07), plain list items with the state in words.
 */
const global = {
    mocks: {
        $t: (key: string, replace: Record<string, string> = {}) =>
            Object.entries(replace).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
    },
};

type Claim = Konventix.Resources.Data.SeatClaimData;

const claim = {
    resourceTypeIds: ['cat-1'],
    quantity: 1,
} as unknown as Claim;

function mountList(props: Record<string, unknown> = {}) {
    return mount(PlanListView, {
        props: {
            plan: hall,
            categories: [category],
            availability: { a1: 'free', a2: 'booked' },
            ...props,
        },
        global,
    });
}

describe('PlanListView without a claim', () => {
    it('is a read-only list: every place is a list item, none is a button', () => {
        const wrapper = mountList();

        expect(wrapper.findAll('button')).toHaveLength(0);
        expect(wrapper.findAll('li')).toHaveLength(2);
        expect(wrapper.find('[aria-pressed]').exists()).toBe(false);
        expect(wrapper.find('[aria-disabled]').exists()).toBe(false);
    });

    it("says each place's state and category in words, not by colour", () => {
        const wrapper = mountList({
            availability: { a1: 'free', a2: 'booked' },
        });
        const [first, second] = wrapper.findAll('li');

        expect(first.text()).toContain('A-1');
        expect(first.text()).toContain('Free');
        expect(first.text()).toContain('Standard');
        expect(second.text()).toContain('A-2');
        expect(second.text()).toContain('Taken');
    });

    it("tells unavailable from taken, and reads the viewer's own place as theirs", () => {
        const wrapper = mountList({
            availability: { a1: 'mine', a2: 'unavailable' },
        });
        const states = wrapper
            .findAll('[data-list-place-id]')
            .map((item) => [
                item.attributes('data-list-place-id'),
                item.attributes('data-state'),
            ]);

        expect(states).toEqual([
            ['a1', 'mine'],
            ['a2', 'unavailable'],
        ]);
        expect(wrapper.text()).toContain('Yours');
        expect(wrapper.text()).toContain('Unavailable');
    });

    it("groups places under their zone and row, as the picker's list does", () => {
        const wrapper = mountList();

        expect(wrapper.find('h3').text()).toBe('Hall');
        expect(wrapper.find('h4').text()).toBe('Row A');
    });

    it('emits nothing: there is nothing to choose', async () => {
        const wrapper = mountList();

        await wrapper.get('li').trigger('click');

        expect(wrapper.emitted('toggle')).toBeUndefined();
        expect(wrapper.emitted('hint')).toBeUndefined();
    });
});

describe('PlanListView with a claim (the picker)', () => {
    it('keeps one button per place, pressed when selected', async () => {
        const wrapper = mountList({ claim, selectedIds: ['a1'] });
        const buttons = wrapper.findAll('button');

        expect(buttons).toHaveLength(2);
        expect(buttons[0].attributes('aria-pressed')).toBe('true');
        expect(buttons[1].attributes('aria-disabled')).toBe('true');

        await buttons[0].trigger('click');

        expect(wrapper.emitted('toggle')).toEqual([['a1']]);
    });

    it('explains a place that cannot be chosen instead of toggling it', async () => {
        const wrapper = mountList({ claim, selectedIds: [] });

        await wrapper.findAll('button')[1].trigger('click');

        expect(wrapper.emitted('hint')).toEqual([['taken']]);
        expect(wrapper.emitted('toggle')).toBeUndefined();
    });
});

describe('PlanListView names (ADR-0089)', () => {
    const names = {
        a1: { username: 'berta', profileUrl: '/u/berta' },
        a2: { username: 'carl', profileUrl: null },
    };

    it('names nobody unless it is given names', () => {
        const wrapper = mountList({
            availability: { a1: 'booked', a2: 'booked' },
        });

        expect(wrapper.find('[data-list-place-name]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('@');
    });

    it('writes the handle on the place, as a link only where a profile can be opened', () => {
        const wrapper = mountList({
            availability: { a1: 'booked', a2: 'booked' },
            names,
        });
        const [first, second] = wrapper.findAll('li');

        expect(first.get('[data-list-place-name] a').attributes('href')).toBe(
            '/u/berta',
        );
        expect(first.get('[data-list-place-name]').text()).toBe('@berta');
        expect(second.get('[data-list-place-name]').text()).toBe('@carl');
        expect(second.find('a').exists()).toBe(false);
    });
});

describe('PlanListView inspectable (D-RES-16, ADR-0093)', () => {
    it('stays a list of text, with no control at all, unless the host asks for the card', () => {
        const wrapper = mountList();

        expect(wrapper.findAll('button')).toHaveLength(0);
    });

    it("makes each place's label one button that opens the host's card with the button as its anchor", async () => {
        const wrapper = mountList({ inspectable: true });
        const buttons = wrapper.findAll('[data-list-place-inspect]');

        expect(wrapper.findAll('button')).toHaveLength(2);
        expect(buttons.map((button) => button.text())).toEqual(['A-1', 'A-2']);
        expect(buttons[0].attributes('aria-label')).toBe('Details of A-1');
        expect(buttons[0].attributes('aria-haspopup')).toBe('dialog');

        await buttons[1].trigger('click');

        expect(wrapper.emitted('inspect')).toEqual([
            ['a2', buttons[1].element],
        ]);
        expect(wrapper.emitted('toggle')).toBeUndefined();
    });

    it('keeps the handle a link of its own, above the button', () => {
        const wrapper = mountList({
            inspectable: true,
            availability: { a1: 'booked', a2: 'booked' },
            names: { a1: { username: 'berta', profileUrl: '/u/berta' } },
        });

        expect(wrapper.get('[data-list-place-name] a').classes()).toContain(
            'relative',
        );
        expect(wrapper.get('[data-list-place-name] a').attributes('href')).toBe(
            '/u/berta',
        );
    });

    it("does not turn the picker's list, which has a claim, into anything else", () => {
        const wrapper = mountList({ claim, inspectable: true });

        expect(wrapper.find('[data-list-place-inspect]').exists()).toBe(false);
        expect(wrapper.findAll('button')).toHaveLength(2);
    });
});
