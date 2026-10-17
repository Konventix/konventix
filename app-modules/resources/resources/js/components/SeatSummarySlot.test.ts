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
