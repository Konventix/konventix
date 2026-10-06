// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { WallEntry } from './wall';
import WallLine from './WallLine.vue';

/**
 * Spec A6: one line of a room as participants see it. A system line is
 * worded on the client from its kind and params — never "Unknown" with an
 * empty body — a game line names the player by handle when linked and by
 * the in-game name in italics otherwise, and a role chip marks sides and
 * desk. Icons are decorative; their meaning is in `sr-only` text.
 */
function interpolate(
    key: string,
    replace: Record<string, string> = {},
): string {
    return Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('@/lib/datetime', () => ({
    formatTime: () => '10:00',
    formatDateTime: (value: string) => value,
}));

function line(fields: Record<string, unknown>): WallEntry {
    return {
        id: '01J00000000000000000000001',
        roomId: 'room-1',
        authorUserId: 'u-2',
        authorDisplayName: 'Bob',
        body: 'Hallo',
        postedAt: '2026-10-06T10:00:00+00:00',
        ...fields,
    } as unknown as WallEntry;
}

function render(entry: WallEntry, sideNames: Record<string, string> = {}) {
    return mount(WallLine, {
        props: { entry, sideNames },
        global: { mocks: { $t: interpolate } },
    });
}

describe('WallLine', () => {
    const names = { '1': 'Team Rot', '2': 'Team Blau' };

    it('words a system line from its kind and params, with a text alternative for its icon', () => {
        const wrapper = render(
            line({
                authorUserId: null,
                authorDisplayName: null,
                body: null,
                source: 'system',
                systemKind: 'recorded',
                params: { scores: { '1': 2, '2': 1 }, winnerSide: 1 },
            }),
            names,
        );

        expect(wrapper.text()).toContain(
            'Result recorded: 2:1, Team Rot wins.',
        );
        expect(wrapper.find('.sr-only').text()).toBe('Match update:');
        expect(wrapper.text()).not.toContain('Unknown');
        expect(wrapper.find('svg').attributes('aria-hidden')).toBe('true');
    });

    it('words a correction whose previous winner is absent', () => {
        const wrapper = render(
            line({
                authorUserId: null,
                authorDisplayName: null,
                body: null,
                source: 'system',
                systemKind: 'corrected',
                params: { winnerSide: 2 },
            }),
            names,
        );

        expect(wrapper.text()).toContain(
            'The organisers corrected the result: Team Blau wins.',
        );
    });

    it('still says something for a system line without params', () => {
        const wrapper = render(
            line({
                authorUserId: null,
                authorDisplayName: null,
                body: null,
                source: 'system',
                systemKind: 'voided_by_correction',
                params: null,
            }),
        );

        expect(wrapper.text()).toContain(
            'A correction voided this result; the match is played again.',
        );
    });

    it('shows an unlinked player by the in-game name, in italics, marked as said in the game', () => {
        const wrapper = render(
            line({
                authorUserId: null,
                authorDisplayName: null,
                body: 'gg wp',
                source: 'game',
                authorLabel: 'xX_Sniper_Xx',
            }),
        );

        const name = wrapper.find('.italic');
        expect(name.text()).toBe('xX_Sniper_Xx (in game)');
        expect(wrapper.text()).toContain('Said in the game:');
        expect(wrapper.text()).toContain('gg wp');
        expect(wrapper.text()).not.toContain('Unknown');
    });

    it('shows a linked player by their handle', () => {
        const wrapper = render(
            line({
                authorUserId: 'u-7',
                authorDisplayName: 'sniper',
                body: 'gg',
                source: 'game',
                authorLabel: 'xX_Sniper_Xx',
            }),
        );

        expect(wrapper.text()).toContain('sniper');
        expect(wrapper.text()).not.toContain('(in game)');
        expect(wrapper.text()).toContain('Said in the game:');
    });

    it('marks a side with its chip and names it for a screen reader', () => {
        const wrapper = render(line({ authorRole: 'side_b' }), names);

        expect(wrapper.find('[aria-hidden="true"]').text()).toBe('B');
        expect(wrapper.text()).toContain('Team Blau');
    });

    it('marks the desk with the staff chip', () => {
        const wrapper = render(line({ authorRole: 'staff' }), names);

        expect(wrapper.find('[aria-hidden="true"]').text()).toBe(
            'Tournament desk',
        );
        expect(wrapper.text()).toContain('Tournament desk');
    });

    it('shows a plain web line as before, without a chip', () => {
        const wrapper = render(line({}));

        expect(wrapper.text()).toContain('Bob');
        expect(wrapper.text()).toContain('Hallo');
        expect(wrapper.find('.sr-only').exists()).toBe(false);
    });

    it('shows a removed line as the tombstone, with neither body nor author', () => {
        const wrapper = render({
            id: '01J00000000000000000000001',
            roomId: 'room-1',
            removedAt: '2026-10-06T10:01:00+00:00',
        });

        expect(wrapper.text()).toBe('Removed by the organisers');
    });
});
