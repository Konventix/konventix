// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const block = vi.hoisted(() => ({ loads: 0 }));

vi.mock('./blocks/PublicSeatplanBlock.vue', () => {
    block.loads++;

    return {
        // `defineAsyncComponent` only unwraps `default` from an ES module.
        __esModule: true,
        default: {
            props: ['planName', 'planUrl'],
            template: '<section data-block>{{ planName }}</section>',
        },
    };
});

import EventSeatplansSection from './EventSeatplansSection.vue';

function resolved(name: string) {
    return {
        found: true,
        planName: name,
        floorLabel: null,
        showLegend: true,
        showStations: true,
        showAnnotations: true,
        planUrl: `/seatplans/e1/${name}`,
        occupancyUrl: `/seatplans/e1/${name}/occupancy`,
        mineUrl: `/my/seatplans/e1/${name}`,
        profileLinksUrl: null,
    };
}

describe('EventSeatplansSection', () => {
    it('renders nothing for an event without plans to show', () => {
        const wrapper = mount(EventSeatplansSection, { props: { plans: [] } });

        expect(wrapper.find('[data-event-seatplans]').exists()).toBe(false);
    });

    it('does not load the block for an event without plans, whose page is still selling', async () => {
        mount(EventSeatplansSection, { props: { plans: [] } });
        await flushPromises();

        expect(block.loads).toBe(0);
    });

    it('draws one block per plan, in the order the server gave', async () => {
        const wrapper = mount(EventSeatplansSection, {
            props: { plans: [resolved('Hall'), resolved('Gallery')] },
        });
        await vi.waitFor(() =>
            expect(wrapper.findAll('[data-block]')).toHaveLength(2),
        );

        expect(
            wrapper.findAll('[data-block]').map((block) => block.text()),
        ).toEqual(['Hall', 'Gallery']);
    });
});
