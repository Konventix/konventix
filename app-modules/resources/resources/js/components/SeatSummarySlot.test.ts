// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import SeatSummarySlot from './SeatSummarySlot.vue';

/**
 * #482: the orga's hint above a claim reads "released" when the claim has
 * no seat left (state `unplaced`) and "changed" while it still holds one;
 * without a timestamp neither shows.
 */
const global = {
    stubs: { Link: { template: '<a><slot /></a>' } },
    mocks: {
        $t: (key: string, replacements: Record<string, string> = {}) =>
            Object.entries(replacements).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
    },
};

function summary(overrides: Record<string, unknown> = {}) {
    return {
        registrationId: 'reg-1',
        claimState: 'placed',
        quantity: 1,
        placeRefs: ['A-1'],
        noFreePlaces: false,
        seatingMode: 'pick',
        admissions: [],
        categoryNames: [],
        operatorChangedAt: '2026-10-17T10:00:00+02:00',
        ...overrides,
    };
}

function hint(overrides: Record<string, unknown>): string | null {
    const wrapper = mount(SeatSummarySlot, {
        props: { summary: summary(overrides) as never },
        global,
    });
    const hints = wrapper
        .findAll('p[role="status"]')
        .map((node) => node.text())
        .filter((text) => text.startsWith('The orga '));

    return hints.length > 0 ? hints.join(' ') : null;
}

describe('SeatSummarySlot hint', () => {
    it('says the orga released the seat above an unplaced claim', () => {
        const text = hint({ claimState: 'unplaced', placeRefs: [] });

        expect(text).toContain('The orga released your seat on');
        expect(text).not.toContain('changed');
    });

    it('says the orga changed the seat above a placed claim', () => {
        const text = hint({ claimState: 'placed' });

        expect(text).toContain('The orga changed your seat on');
        expect(text).not.toContain('released');
    });

    it('shows neither without a timestamp', () => {
        expect(hint({ operatorChangedAt: null })).toBeNull();
        expect(
            hint({
                claimState: 'unplaced',
                placeRefs: [],
                operatorChangedAt: null,
            }),
        ).toBeNull();
    });
});

/**
 * #613 (ADR-0090 §7.4): a row ticket shows its row card — label, people and
 * seats, "Change row" while the buyer may switch — and offers the buyer a
 * seat choice only for a ticket they hold themselves (D-RES-12).
 */
describe('SeatSummarySlot row card', () => {
    function rowSummary(overrides: Record<string, unknown> = {}) {
        return summary({
            quantity: 4,
            placeRefs: ['A-01', 'A-02', 'A-03', 'A-04'],
            operatorChangedAt: null,
            admissions: [
                {
                    admissionId: 'a1',
                    number: 1,
                    placeRef: 'A-02',
                    isHeld: true,
                    heldByViewer: true,
                },
                {
                    admissionId: 'a2',
                    number: 2,
                    placeRef: null,
                    isHeld: true,
                    heldByViewer: false,
                },
                {
                    admissionId: 'a3',
                    number: 3,
                    placeRef: null,
                    isHeld: false,
                    heldByViewer: false,
                },
            ],
            row: {
                label: 'Reihe 3',
                seatCount: 4,
                people: 3,
                picked: 1,
                groupName: 'Clan XY',
                mayChange: true,
                ...overrides,
            },
        });
    }

    it('names the row, the group and the figures, and links "Change row"', () => {
        const wrapper = mount(SeatSummarySlot, {
            props: { summary: rowSummary() as never },
            global,
        });
        const card = wrapper.get('[data-test="row-card"]');

        expect(card.text()).toContain('Reihe 3');
        expect(card.text()).toContain('Clan XY');
        expect(card.text()).toContain('Change row');
        expect(wrapper.text()).not.toContain('Change your seat');
    });

    it('hides "Change row" when the buyer may not switch', () => {
        const wrapper = mount(SeatSummarySlot, {
            props: { summary: rowSummary({ mayChange: false }) as never },
            global,
        });

        expect(wrapper.get('[data-test="row-card"]').text()).not.toContain(
            'Change row',
        );
    });

    it('lets the buyer choose only the seat of a ticket they hold', () => {
        const wrapper = mount(SeatSummarySlot, {
            props: { summary: rowSummary() as never },
            global,
        });
        const lines = wrapper.findAll('li').map((line) => line.text());

        expect(lines[0]).toContain('Change seat');
        expect(lines[1]).toContain('Its holder picks the seat');
        expect(lines[2]).toContain('Hand it out; its holder picks the seat');
    });
});
