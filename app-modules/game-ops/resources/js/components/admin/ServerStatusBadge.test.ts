// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ServerStatusBadge from './ServerStatusBadge.vue';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

type Status = Konventix.GameOps.Data.ServerStatusData;

function status(overrides: Partial<Status> = {}): Status {
    return {
        online: true,
        players: 7,
        maxPlayers: 10,
        map: 'de_mirage',
        version: '1.40',
        name: 'Test Cup',
        latencyMs: 23,
        checkedAt: '2026-11-20T18:00:00+00:00',
        ...overrides,
    };
}

describe('ServerStatusBadge', () => {
    it('says unknown while nothing is known', () => {
        const wrapper = mount(ServerStatusBadge, { props: { status: null } });

        expect(wrapper.text()).toBe('Unknown');
    });

    it('shows players and puts map and latency in the title', () => {
        const wrapper = mount(ServerStatusBadge, {
            props: { status: status() },
        });

        expect(wrapper.text()).toBe('Online 7/10');
        expect(wrapper.attributes('title')).toBe('de_mirage · 23 ms');
    });

    it('says offline without a title', () => {
        const wrapper = mount(ServerStatusBadge, {
            props: { status: status({ online: false, players: null }) },
        });

        expect(wrapper.text()).toBe('Offline');
        expect(wrapper.attributes('title')).toBeUndefined();
    });

    it('says only online when the count is unknown', () => {
        const wrapper = mount(ServerStatusBadge, {
            props: { status: status({ players: null, maxPlayers: null }) },
        });

        expect(wrapper.text()).toBe('Online');
    });
});
