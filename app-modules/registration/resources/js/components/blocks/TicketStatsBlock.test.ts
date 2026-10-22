// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import TicketStatsBlock from './TicketStatsBlock.vue';

/**
 * The `ticket-stats` block's display modes (D-REG-25): exact numbers with a
 * bar, or the status alone — a status-only block has no number to print, so
 * nothing in its text may be one — and the states a row can be in.
 */
type Row = Konventix.Registration.Data.TicketStatsRowData;

const row = (overrides: Partial<Row> = {}): Row => ({
    name: null,
    state: 'on-sale',
    salesStart: null,
    sold: 25,
    total: 100,
    available: 75,
    ...overrides,
});

const hidden = { sold: null, total: null, available: null };

function mountBlock(props: {
    rows: Row[];
    display?: 'numbers' | 'status';
    found?: boolean;
    heading?: string | null;
}) {
    return mount(TicketStatsBlock, {
        props: {
            found: props.found ?? true,
            heading: props.heading === undefined ? 'Wintercon' : props.heading,
            display: props.display ?? 'numbers',
            rows: props.rows,
        },
        global: {
            mocks: {
                $t: (key: string, values: Record<string, string> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('TicketStatsBlock with exact numbers', () => {
    it('prints the status, the figures and a bar filled with the sold share', () => {
        const wrapper = mountBlock({ rows: [row()] });

        expect(wrapper.get('h2').text()).toBe('Wintercon');
        expect(wrapper.find('[role="status"]').exists()).toBe(true);
        expect(wrapper.get('[data-test="ticket-stats-status"]').text()).toBe(
            '75 available',
        );
        expect(wrapper.get('[data-test="ticket-stats-figures"]').text()).toBe(
            '25 of 100 sold',
        );
        expect(
            wrapper
                .get('[data-test="ticket-stats-fill"]')
                .attributes('data-share'),
        ).toBe('25');
        expect(
            wrapper
                .get('[data-test="ticket-stats-bar"]')
                .attributes('aria-hidden'),
        ).toBe('true');
    });

    it('names each registration type of a per-type listing', () => {
        const wrapper = mountBlock({
            rows: [
                row({
                    name: 'Early Bird',
                    sold: 5,
                    total: 6,
                    available: 1,
                    state: 'few-left',
                }),
                row({ name: 'Regular' }),
            ],
        });

        expect(wrapper.findAll('[data-test="ticket-stats-row"]')).toHaveLength(
            2,
        );
        expect(
            wrapper
                .findAll('[data-test="ticket-stats-name"]')
                .map((name) => name.text()),
        ).toEqual(['Early Bird', 'Regular']);
        expect(
            wrapper.findAll('[data-test="ticket-stats-status"]')[0].text(),
        ).toBe('Only 1 left');
    });

    it('prints sold alone and draws no bar for a group without a ceiling', () => {
        const wrapper = mountBlock({
            rows: [row({ total: null, available: null })],
        });

        expect(wrapper.get('[data-test="ticket-stats-figures"]').text()).toBe(
            '25 sold',
        );
        expect(wrapper.find('[data-test="ticket-stats-bar"]').exists()).toBe(
            false,
        );
        expect(wrapper.get('[data-test="ticket-stats-status"]').text()).toBe(
            'Available',
        );
    });

    it('shows a full bar and "Sold out" when nothing is left', () => {
        const wrapper = mountBlock({
            rows: [row({ state: 'sold-out', sold: 100, available: 0 })],
        });

        expect(wrapper.get('[data-test="ticket-stats-status"]').text()).toBe(
            'Sold out',
        );
        expect(
            wrapper
                .get('[data-test="ticket-stats-fill"]')
                .attributes('data-share'),
        ).toBe('100');
    });

    it('announces a sale that has not started and prints no figures yet', () => {
        const wrapper = mountBlock({
            rows: [
                row({
                    state: 'before-sale',
                    salesStart: '2026-11-01T10:00:00+01:00',
                    sold: 0,
                }),
            ],
        });

        expect(
            wrapper.get('[data-test="ticket-stats-status"]').text(),
        ).toContain('Sale starts on');
        expect(
            wrapper.find('[data-test="ticket-stats-figures"]').exists(),
        ).toBe(false);
        expect(wrapper.find('[data-test="ticket-stats-bar"]').exists()).toBe(
            false,
        );
    });

    it('says the sale ended and keeps the final tally', () => {
        const wrapper = mountBlock({
            rows: [row({ state: 'after-sale', sold: 80, available: 20 })],
        });

        expect(wrapper.get('[data-test="ticket-stats-status"]').text()).toBe(
            'Sale ended',
        );
        expect(wrapper.get('[data-test="ticket-stats-figures"]').text()).toBe(
            '80 of 100 sold',
        );
    });
});

describe('TicketStatsBlock reduced to its status', () => {
    it('says available, only a few left and sold out in words', () => {
        const wrapper = mountBlock({
            display: 'status',
            rows: [
                row({ ...hidden, name: 'A' }),
                row({ ...hidden, name: 'B', state: 'few-left' }),
                row({ ...hidden, name: 'C', state: 'sold-out' }),
            ],
        });

        expect(
            wrapper
                .findAll('[data-test="ticket-stats-status"]')
                .map((status) => status.text()),
        ).toEqual(['Available', 'Only a few left', 'Sold out']);
    });

    it("prints no figure and draws no bar, so no number is in the markup but the types' names", () => {
        const wrapper = mountBlock({
            display: 'status',
            rows: [row({ ...hidden, state: 'few-left' })],
        });

        expect(
            wrapper.find('[data-test="ticket-stats-figures"]').exists(),
        ).toBe(false);
        expect(wrapper.find('[data-test="ticket-stats-bar"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).not.toMatch(/\d/);
    });

    it('still announces the start of a sale', () => {
        const wrapper = mountBlock({
            display: 'status',
            rows: [
                row({
                    ...hidden,
                    state: 'before-sale',
                    salesStart: '2026-11-01T10:00:00+01:00',
                }),
            ],
        });

        expect(
            wrapper.get('[data-test="ticket-stats-status"]').text(),
        ).toContain('Sale starts on');
    });
});

describe('TicketStatsBlock without anything to show', () => {
    it('renders nothing for an event that cannot be shown', () => {
        expect(
            mountBlock({ found: false, rows: [] })
                .find('[data-test="ticket-stats"]')
                .exists(),
        ).toBe(false);
    });

    it('renders nothing without rows', () => {
        expect(
            mountBlock({ rows: [] })
                .find('[data-test="ticket-stats"]')
                .exists(),
        ).toBe(false);
    });

    it('falls back to a generic heading', () => {
        expect(
            mountBlock({ rows: [row()], heading: null })
                .get('h2')
                .text(),
        ).toBe('Ticket sales');
    });
});
