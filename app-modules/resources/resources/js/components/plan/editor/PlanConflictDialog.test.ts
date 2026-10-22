// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import PlanConflictDialog from './PlanConflictDialog.vue';

// The real dialog teleports its content to the body behind a focus trap; the
// panel under test is the content, so the shell renders its slot in place.
vi.mock('@/components/ui/dialog', async () => {
    const { defineComponent, h } = await import('vue');
    const shell = (name: string) =>
        defineComponent({
            name,
            setup:
                (_props, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        });

    return {
        Dialog: shell('Dialog'),
        DialogContent: shell('DialogContent'),
        DialogDescription: shell('DialogDescription'),
        DialogFooter: shell('DialogFooter'),
        DialogHeader: shell('DialogHeader'),
        DialogTitle: shell('DialogTitle'),
    };
});

/**
 * The save came back 422 with conflicts. An ordinary one can be released; a
 * `row_booked` one (ADR-0090) cannot — a row ticket holds the whole row — so
 * with one present there is nothing to release, only the way out.
 */
type Conflict = Konventix.Resources.Data.PlanConflictData;

const global = {
    mocks: {
        $t: (key: string, replacements: Record<string, string> = {}) =>
            Object.entries(replacements).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
        $tChoice: (key: string, count: number) => `${key} (${count})`,
    },
};

function conflict(overrides: Partial<Conflict> = {}): Conflict {
    return {
        placeId: 'p1',
        ref: 'A-01',
        label: 'A-01',
        reason: 'deleted',
        bookings: [
            {
                bookingId: 'b1',
                holderType: 'registration',
                registrationId: 'reg1',
                claimId: 'c1',
            },
        ],
        rowId: null,
        rowLabel: null,
        ...overrides,
    };
}

function mountDialog(conflicts: Conflict[]) {
    return mount(PlanConflictDialog, {
        props: { open: true, conflicts, processing: false },
        global,
        attachTo: document.body,
    });
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('PlanConflictDialog', () => {
    it('offers to release ordinary conflicts, naming only those places', async () => {
        const wrapper = mountDialog([conflict()]);
        const release = [...document.body.querySelectorAll('button')].find(
            (button) => button.textContent?.includes('Release'),
        );

        expect(release).toBeDefined();

        release?.click();
        await wrapper.vm.$nextTick();

        expect(wrapper.emitted('resolve')).toEqual([
            [[{ placeId: 'p1', resolution: 'release' }]],
        ]);
    });

    it('says a booked row cannot change and offers no release, whatever else is in the list', () => {
        mountDialog([
            conflict(),
            conflict({
                placeId: 'p9',
                ref: 'B-03',
                reason: 'row_booked',
                rowId: 'r1',
                rowLabel: 'Reihe 3',
            }),
        ]);

        const text = document.body.textContent ?? '';
        const buttons = [...document.body.querySelectorAll('button')].map(
            (button) => button.textContent?.trim() ?? '',
        );

        expect(text).toContain('A booked row cannot be changed');
        expect(text).toContain('Reihe 3');
        expect(text).toContain('B-03');
        expect(buttons.some((name) => name.includes('Release'))).toBe(false);
        expect(buttons).toContain('Keep the plan as saved');
    });
});
