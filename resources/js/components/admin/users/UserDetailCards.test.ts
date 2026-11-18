// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import UserFootprintCard from './UserFootprintCard.vue';
import UserLinkedAccountsCard from './UserLinkedAccountsCard.vue';
import UserSecurityCard from './UserSecurityCard.vue';
import UserSettingsCard from './UserSettingsCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));
vi.mock('@/routes/admin/search', () => ({
    index: (options: { query: { q: string } }) => ({
        url: `/admin/search?q=${options.query.q}`,
    }),
}));

const global = { mocks: { $t: (key: string) => key } };

describe('the account page detail cards (#800)', () => {
    it('shows the security facts and never offers a secret', () => {
        const wrapper = mount(UserSecurityCard, {
            props: {
                security: {
                    passwordSet: true,
                    twoFactorEnabled: false,
                    twoFactorPending: true,
                    passkeys: [
                        {
                            id: 'p1',
                            name: 'Phone',
                            authenticator: null,
                            lastUsedAt: null,
                            createdAt: '2026-11-01T10:00:00Z',
                        },
                    ],
                    sessionsAvailable: true,
                    sessions: [
                        {
                            device: 'Firefox on Linux',
                            ipAddress: '10.1.2.3',
                            lastActiveAt: '2026-11-18T10:00:00Z',
                        },
                    ],
                },
            },
            global,
        });

        expect(wrapper.text()).toContain('Set');
        expect(wrapper.text()).toContain('Started, not confirmed');
        expect(wrapper.text()).toContain('Phone');
        expect(wrapper.text()).toContain('Firefox on Linux');
        expect(wrapper.text()).toContain('10.1.2.3');
    });

    it('says when sessions cannot be listed', () => {
        const wrapper = mount(UserSecurityCard, {
            props: {
                security: {
                    passwordSet: false,
                    twoFactorEnabled: false,
                    twoFactorPending: false,
                    passkeys: [],
                    sessionsAvailable: false,
                    sessions: [],
                },
            },
            global,
        });

        expect(wrapper.text()).toContain('Not set');
        expect(wrapper.text()).toContain('No passkeys.');
        expect(wrapper.text()).toContain(
            'This installation does not store sessions that could be listed.',
        );
    });

    it('shows the profile and the settings, a null language as following the brand', () => {
        const wrapper = mount(UserSettingsCard, {
            props: {
                profile: {
                    tagline: 'Lag is a lifestyle',
                    statusEmoji: null,
                    socialLinks: [{ network: 'steam', url: 'lagger' }],
                    profileVisibility: 'internal',
                    listedInAttendees: true,
                    showSeatPublicly: false,
                },
                settings: {
                    locale: null,
                    timezone: 'Europe/Berlin',
                    emailNotifications: false,
                    consoleShortcuts: true,
                },
            },
            global,
        });

        expect(wrapper.text()).toContain('Lag is a lifestyle');
        expect(wrapper.text()).toContain('lagger');
        expect(wrapper.text()).toContain('Signed-in members of this brand');
        expect(wrapper.text()).toContain('Follows the brand');
        expect(wrapper.text()).toContain('Europe/Berlin');
        expect(wrapper.text()).toContain('Off');
    });

    it('lists linked accounts with the provider id', () => {
        const wrapper = mount(UserLinkedAccountsCard, {
            props: {
                accounts: [
                    {
                        id: 'a1',
                        provider: 'steam',
                        label: 'Steam',
                        nickname: 'lagger',
                        providerUserId: '76561198000000001',
                        profileUrl: null,
                        linkedAt: '2026-11-01T10:00:00Z',
                    },
                ],
            },
            global,
        });

        expect(wrapper.text()).toContain('Steam');
        expect(wrapper.text()).toContain('76561198000000001');
    });

    it('shows the counts and links to the console search only with a username', () => {
        const lines = [{ key: 'orders', label: 'Orders', count: 3 }];
        const withName = mount(UserFootprintCard, {
            props: { lines, username: 'erika' },
            global,
        });
        const withoutName = mount(UserFootprintCard, {
            props: { lines, username: null },
            global,
        });

        expect(withName.text()).toContain('Orders');
        expect(withName.text()).toContain('3');
        expect(withName.find('a').attributes('href')).toBe(
            '/admin/search?q=erika',
        );
        expect(withoutName.find('a').exists()).toBe(false);
    });

    it('draws nothing when no module contributes a line', () => {
        const wrapper = mount(UserFootprintCard, {
            props: { lines: [], username: 'erika' },
            global,
        });

        expect(wrapper.text()).toBe('');
    });
});
