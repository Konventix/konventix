// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { hall } from './__fixtures__/orientationPlan';
import PlanOccupancyList from './PlanOccupancyList.vue';
import type { SeatOverlay } from './seatOverlays';

/**
 * F3d (D-RES-05): the accessible list carries what the seats say. Every
 * place's button names its occupant's competitions in words — team,
 * competition, status — whatever the overlay, and shows the chosen overlay's
 * text under the state, the same words the plan writes on the seat.
 */
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

const berta: OccupancyPlace = {
    state: 'booked',
    holderType: 'registration',
    registrationId: 'r1',
    bookingId: 'b1',
    holderName: 'Berta Beispiel',
    holderUsername: null,
    registrationUrl: null,
    competitionEntries: [
        {
            competitionId: 'c1',
            competitionName: 'CS2 Cup',
            teamName: 'Fragzone',
            status: 'checked_in',
        },
    ],
    seatRow: null,
};

function mountList(overlay?: SeatOverlay) {
    return mount(PlanOccupancyList, {
        props: {
            plan: hall,
            occupancy: { a1: berta },
            selectedId: null,
            ...(overlay === undefined ? {} : { overlay }),
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

function button(wrapper: ReturnType<typeof mountList>, ref: string) {
    const found = wrapper
        .findAll('button')
        .find((b) => b.text().startsWith(ref));

    if (found === undefined) {
        throw new Error(`No button for ${ref}`);
    }

    return found;
}

describe('PlanOccupancyList', () => {
    it("names the occupant's competitions in every button's name, whatever the overlay", () => {
        const name = button(mountList(), 'A-1').attributes('aria-label');

        expect(name).toBe(
            'A-1. Booked. Berta Beispiel. Fragzone, CS2 Cup: Checked in',
        );
        // A free place says it is free and nothing else.
        expect(button(mountList(), 'A-2').attributes('aria-label')).toBe(
            'A-2. Free',
        );
    });

    it('shows no overlay line with the overlay off', () => {
        expect(mountList().findAll('[data-test="overlay-line"]')).toHaveLength(
            0,
        );
    });

    it.each<[SeatOverlay, string]>([
        ['name', 'Berta Beispiel'],
        ['team', 'Fragzone'],
        ['status', 'Checked in'],
    ])("shows the %s overlay's words under the state", (overlay, text) => {
        const lines = mountList(overlay).findAll('[data-test="overlay-line"]');

        expect(lines.map((line) => line.text())).toEqual([text]);
    });
});
