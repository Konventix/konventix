// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

// The real formatter reads the operator's convention from the shared props;
// what this component owes is that it hands the instant to it.
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string | null) =>
        value === null ? '' : `formatted(${value})`,
}));

import AdminInstanceVersion from './AdminInstanceVersion.vue';

const mountVersion = (instance: Konventix.Platform.Data.InstanceVersionData) =>
    mount(AdminInstanceVersion, {
        props: { instance },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => values?.[name] ?? ''),
            },
        },
    });

describe('AdminInstanceVersion', () => {
    it('shows the exact version, the short commit and the build date', () => {
        const wrapper = mountVersion({
            version: '0.34.2',
            commit: 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
            shortCommit: 'f3b9c2a1',
            builtAt: '2026-10-21T12:03:09Z',
        });

        expect(wrapper.text()).toContain('Version 0.34.2');
        expect(wrapper.text()).toContain('Commit f3b9c2a1');
        expect(wrapper.text()).toContain(
            'Built formatted(2026-10-21T12:03:09Z)',
        );
    });

    it('keeps the full commit available as the title of the short one', () => {
        const wrapper = mountVersion({
            version: '0.34.2',
            commit: 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
            shortCommit: 'f3b9c2a1',
            builtAt: null,
        });

        expect(wrapper.find('[title]').attributes('title')).toBe(
            'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
        );
    });

    it('draws only the version for a build that passed neither commit nor date', () => {
        const wrapper = mountVersion({
            version: 'dev',
            commit: null,
            shortCommit: null,
            builtAt: null,
        });

        expect(wrapper.text()).toBe('Version dev');
    });

    it('steps aside when the sidebar is collapsed to icons', () => {
        const wrapper = mountVersion({
            version: '0.34.2',
            commit: null,
            shortCommit: null,
            builtAt: null,
        });

        expect(wrapper.classes()).toContain(
            'group-data-[collapsible=icon]:hidden',
        );
    });
});
