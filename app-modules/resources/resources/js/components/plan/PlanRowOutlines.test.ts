// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { element } from './__fixtures__/orientationPlan';
import PlanRowOutlines from './PlanRowOutlines.vue';
import type { Orientation } from './transform';

/**
 * A row on the plan (ADR-0090, D-RES-09): an outline around its places with
 * its label at the top-left, upright under every turn (D-RES-02), "groups
 * only" and a held or booked row as text tags — never colour alone — and
 * decorative for assistive technology.
 */
type Document = Konventix.Resources.Data.PlanDocumentData;
type RowState = Konventix.Resources.Data.SeatRowStateData;

const document: Document = {
    schema: 'konventix.plan/v1',
    elements: [
        element({
            id: 'p1',
            kind: 'place',
            seatRowId: 'r1',
            x: 1000,
            y: 2000,
        }),
        element({
            id: 'p2',
            kind: 'place',
            seatRowId: 'r1',
            x: 2000,
            y: 2000,
        }),
        element({ id: 'p3', kind: 'place', x: 5000, y: 5000 }),
        element({
            id: 'p4',
            kind: 'place',
            seatRowId: 'r2',
            x: 4000,
            y: 3000,
        }),
    ],
    seatRows: [
        { id: 'r1', label: 'Reihe 3', groupsOnly: true },
        { id: 'r2', label: 'Reihe 4', groupsOnly: false },
        { id: 'empty', label: 'Nobody', groupsOnly: false },
    ],
};

function render(
    props: {
        rowStates?: Record<string, RowState>;
        selectedRowId?: string | null;
        zoom?: number;
        orientation?: Orientation;
    } = {},
) {
    return mount(PlanRowOutlines, {
        props: {
            document,
            rowStates: {},
            selectedRowId: null,
            pxPerUnit: 0.1,
            zoom: 4,
            ...props,
        },
    });
}

describe('PlanRowOutlines', () => {
    it('draws one outline per row that has places, around exactly its places', () => {
        const wrapper = render();
        const rows = wrapper.findAll('[data-row-id]');

        expect(rows.map((row) => row.attributes('data-row-id'))).toEqual([
            'r1',
            'r2',
        ]);

        const rect = rows[0].get('rect');
        // Places 800 x 800 at (1000, 2000) and (2000, 2000), padded by 150.
        expect(Number(rect.attributes('x'))).toBe(850);
        expect(Number(rect.attributes('y'))).toBe(1850);
        expect(Number(rect.attributes('width'))).toBe(2100);
        expect(Number(rect.attributes('height'))).toBe(1100);
    });

    it('writes the label and the groups-only tag as text', () => {
        const wrapper = render();
        const labels = wrapper.findAll('[data-row-label]');

        expect(labels.map((label) => label.text())).toEqual([
            'Reihe 3 · Groups only',
            'Reihe 4',
        ]);
    });

    it('adds the state of a held or booked row as a tag and draws it solid', () => {
        const wrapper = render({
            rowStates: {
                r2: { state: 'booked' } as RowState,
                r1: { state: 'held' } as RowState,
            },
        });
        const [first, second] = wrapper.findAll('[data-row-id]');

        expect(first.get('[data-row-label]').text()).toBe(
            'Reihe 3 · Groups only · Held',
        );
        expect(second.get('[data-row-label]').text()).toBe('Reihe 4 · Booked');
        expect(
            first.get('rect').attributes('stroke-dasharray'),
        ).toBeUndefined();
    });

    it("writes the buyer's group name after the tags (D-RES-14)", () => {
        const wrapper = render({
            rowStates: {
                r1: { state: 'booked', groupName: 'Clan XY' } as RowState,
                r2: { state: 'held', groupName: null } as RowState,
            },
        });

        expect(
            wrapper.findAll('[data-row-label]').map((label) => label.text()),
        ).toEqual([
            'Reihe 3 · Groups only · Booked · Clan XY',
            'Reihe 4 · Held',
        ]);
    });

    it('draws a free row dashed, and the selected row in the accent', () => {
        const wrapper = render({ selectedRowId: 'r2' });
        const [first, second] = wrapper.findAll('[data-row-id] rect');

        expect(first.attributes('stroke-dasharray')).toBeDefined();
        expect(first.classes()).toContain('stroke-text-muted');
        expect(second.classes()).toContain('stroke-accent');
    });

    it('leaves the labels out where they would be unreadable, but keeps the outlines', () => {
        const wrapper = render({ zoom: 0.1 });

        expect(wrapper.findAll('[data-row-id] rect')).toHaveLength(2);
        expect(wrapper.findAll('[data-row-label]')).toHaveLength(0);
    });

    it('is decorative and takes no pointer', () => {
        const root = render().get('[data-row-outlines]');

        expect(root.attributes('aria-hidden')).toBe('true');
        expect(root.classes()).toContain('pointer-events-none');
    });

    it('keeps the label horizontal under a turned view: a counter-rotated frame, not a rotated text', () => {
        const turned = render({ orientation: { quarterTurns: 1 } });
        const plain = render();

        expect(
            plain
                .get('[data-row-label]')
                .element.parentElement?.getAttribute('transform'),
        ).toBeNull();
        expect(
            turned
                .get('[data-row-label]')
                .element.parentElement?.getAttribute('transform'),
        ).toBe('matrix(0 -1 1 0 850 1850)');
    });

    it('uses design tokens only: no literal colour anywhere', () => {
        const html = render({ selectedRowId: 'r1' }).html();

        expect(html).not.toMatch(/#[0-9a-f]{3,8}\b|rgb\(|hsl\(/i);
    });
});
