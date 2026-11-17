// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { category, hall } from './__fixtures__/orientationPlan';
import PlanSeatLabels from './PlanSeatLabels.vue';
import PlanViewScene from './PlanViewScene.vue';

/**
 * F3d (D-RES-05, D-RES-02): the organiser's plan writes the chosen overlay
 * into each occupied seat — upright under every turn, decorative for
 * assistive technology (the list says it in words), hidden on a screen where
 * it would be too small to read but still printed.
 */
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

const global = { mocks: { $t: (key: string) => key } };

function occupied(overrides: Partial<OccupancyPlace> = {}): OccupancyPlace {
    return {
        state: 'booked',
        holderType: 'registration',
        registrationId: 'r1',
        bookingId: 'b1',
        holderName: 'Berta Beispiel',
        holderUsername: null,
        registrationUrl: null,
        seatRow: null,
        competitionEntries: [
            {
                competitionId: 'c1',
                competitionName: 'CS2 Cup',
                teamName: 'Fragzone',
                status: 'playing',
            },
        ],
        ...overrides,
    };
}

const occupancy: Record<string, OccupancyPlace> = {
    a1: occupied(),
    a2: occupied({
        holderName: 'Carl Contoso',
        holderUsername: null,
        competitionEntries: [],
    }),
};

function mountScene(props: Record<string, unknown> = {}) {
    return mount(PlanViewScene, {
        props: {
            plan: hall,
            categories: [category],
            states: { a1: 'booked', a2: 'booked' },
            viewpointStation: null,
            selectedPlaceId: null,
            orientation: { quarterTurns: 0 },
            view: null,
            occupancy,
            ...props,
        },
        global,
    });
}

function labels(wrapper: ReturnType<typeof mountScene>) {
    return wrapper.findAll('[data-seat-label]');
}

describe('the seat overlay on the plan', () => {
    it('draws nothing with the overlay off or without an occupancy', () => {
        expect(labels(mountScene())).toHaveLength(0);
        expect(labels(mountScene({ overlay: 'none' }))).toHaveLength(0);
        expect(
            labels(mountScene({ overlay: 'name', occupancy: undefined })),
        ).toHaveLength(0);
    });

    it("writes each occupant's name into their seat, fitted to it", () => {
        const wrapper = mountScene({ overlay: 'name' });

        expect(
            labels(wrapper).map((label) => label.attributes('data-seat-label')),
        ).toEqual(['a1', 'a2']);
        // A-1 is 800 mm wide: "Berta Beispiel" is cut to what fits.
        const text = labels(wrapper)[0].get('text');

        expect(text.text()).toBe('Berta…');
        expect(text.attributes('x')).toBe('2100');
        expect(text.attributes('text-anchor')).toBe('middle');
        expect(text.attributes('paint-order')).toBe('stroke');
        expect(
            wrapper.get('[data-seat-labels]').attributes('aria-hidden'),
        ).toBe('true');
    });

    it('writes the team and leaves a seat of somebody in no tournament blank', () => {
        const wrapper = mountScene({ overlay: 'team' });

        expect(labels(wrapper)).toHaveLength(1);
        // Seven characters fit an 800 mm seat.
        expect(labels(wrapper)[0].text()).toBe('Fragzo…');
    });

    it('marks the status with a dot beside the word', () => {
        const wrapper = mountScene({ overlay: 'status' });
        const label = labels(wrapper)[0];

        expect(label.text()).toBe('Playing');
        expect(label.get('circle').attributes('fill')).toBe('var(--accent)');
    });

    it('keeps every label horizontal under a turn: counter-rotated about its seat', async () => {
        const wrapper = mountScene({ overlay: 'team' });

        expect(labels(wrapper)[0].attributes('transform')).toBeUndefined();

        await wrapper.setProps({ orientation: { quarterTurns: 1 } });

        const transform = labels(wrapper)[0].attributes('transform');

        // R⁻¹ for a quarter turn clockwise, about the seat's centre (2100, 1600).
        expect(transform).toBe('matrix(0 -1 1 0 2100 1600)');
    });

    it('hides a label too small for the screen and prints it all the same', () => {
        // jsdom lays nothing out: the scene has no size, so no label is legible.
        const label = labels(mountScene({ overlay: 'name' }))[0];

        expect(label.classes()).toEqual(['hidden', 'print:inline']);
    });
});

describe('the handles of the public plan on the seats (ADR-0089)', () => {
    function mountWords(
        words: Record<string, string>,
        props: Record<string, unknown> = {},
    ) {
        return mount(PlanSeatLabels, {
            props: {
                document: hall.document,
                words,
                orientation: { quarterTurns: 0 },
                pxPerUnit: 1,
                zoom: 1,
                ...props,
            },
            global,
        });
    }

    it('writes each handle into its seat and nothing on the others', () => {
        const wrapper = mountWords({ a1: '@berta' });

        expect(
            wrapper
                .findAll('[data-seat-label]')
                .map((label) => label.attributes('data-seat-label')),
        ).toEqual(['a1']);
        expect(wrapper.get('[data-seat-label] text').text()).toBe('@berta');
        expect(
            wrapper.get('[data-seat-labels]').attributes('data-overlay'),
        ).toBe('handles');
        expect(
            wrapper.get('[data-seat-labels]').attributes('aria-hidden'),
        ).toBe('true');
        // No marker: a handle carries no status.
        expect(wrapper.find('circle').exists()).toBe(false);
    });

    it('cuts a long handle with an ellipsis but never to initials', () => {
        const wrapper = mountWords({ a1: '@berta_the_great' });

        expect(wrapper.get('[data-seat-label] text').text()).toBe('@berta…');
    });

    it('draws nothing without words, and stays upright under a turn', async () => {
        expect(mountWords({}).findAll('[data-seat-label]')).toHaveLength(0);

        const wrapper = mountWords({ a1: '@berta' });
        await wrapper.setProps({ orientation: { quarterTurns: 1 } });

        expect(wrapper.get('[data-seat-label]').attributes('transform')).toBe(
            'matrix(0 -1 1 0 2100 1600)',
        );
    });

    it('keeps drawing the organiser overlay when there are no words', () => {
        const wrapper = mount(PlanSeatLabels, {
            props: {
                document: hall.document,
                occupancy,
                overlay: 'name',
                orientation: { quarterTurns: 0 },
                pxPerUnit: 1,
                zoom: 1,
            },
            global,
        });

        expect(wrapper.findAll('[data-seat-label]')).toHaveLength(2);
        expect(
            wrapper.get('[data-seat-labels]').attributes('data-overlay'),
        ).toBe('name');
    });
});
