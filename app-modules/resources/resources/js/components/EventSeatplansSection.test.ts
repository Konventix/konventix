// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('./blocks/PublicSeatplanBlock.vue', () => ({
    default: {
        props: ['planName', 'planUrl'],
        template: '<section data-block>{{ planName }}</section>',
    },
}));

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

    it('draws one block per plan, in the order the server gave', () => {
        const wrapper = mount(EventSeatplansSection, {
            props: { plans: [resolved('Hall'), resolved('Gallery')] },
        });

        expect(
            wrapper.findAll('[data-block]').map((block) => block.text()),
        ).toEqual(['Hall', 'Gallery']);
    });
});
