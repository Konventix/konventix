// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import UserAccountActionsCard from './UserAccountActionsCard.vue';
import UserFootprintCard from './UserFootprintCard.vue';
import UserLinkedAccountsCard from './UserLinkedAccountsCard.vue';
import UserSecurityCard from './UserSecurityCard.vue';
import UserSettingsCard from './UserSettingsCard.vue';

const { del, post, confirmed } = vi.hoisted(() => ({
    del: vi.fn(),
    post: vi.fn(),
    confirmed: { value: true },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { delete: del, post },
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        isDirty: false,
        put: vi.fn(),
        reset: vi.fn(),
        clearErrors: vi.fn(),
    }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => async () => confirmed.value,
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/routes/admin/users/two-factor', () => ({
    reset: (id: string) => ({ url: `/admin/users/${id}/two-factor` }),
}));
vi.mock('@/routes/admin/users/passkeys', () => ({
    destroy: (args: { user: string; credential: string }) => ({
        url: `/admin/users/${args.user}/passkeys/${args.credential}`,
    }),
}));
vi.mock('@/routes/admin/users/sessions', () => ({
    destroy: (id: string) => ({ url: `/admin/users/${id}/sessions` }),
}));
vi.mock('@/routes/admin/users/social-accounts', () => ({
    destroy: (args: { user: string; identity: string }) => ({
        url: `/admin/users/${args.user}/social-accounts/${args.identity}`,
    }),
}));
vi.mock('@/routes/admin/users/profile-fields', () => ({
    update: (id: string) => ({ url: `/admin/users/${id}/profile-fields` }),
}));
vi.mock('@/routes/admin/users/password-reset', () => ({
    send: (id: string) => ({ url: `/admin/users/${id}/password-reset` }),
}));
vi.mock('@/routes/admin/users/verification', () => ({
    resend: (id: string) => ({ url: `/admin/users/${id}/verification/resend` }),
    mark: (id: string) => ({ url: `/admin/users/${id}/verification` }),
}));
vi.mock('@/routes/admin/subject-requests', () => ({
    index: () => ({ url: '/admin/subject-requests' }),
}));
vi.mock('@/routes/admin/search', () => ({
    index: (options: { query: { q: string } }) => ({
        url: `/admin/search?q=${options.query.q}`,
    }),
}));

const global = { mocks: { $t: (key: string) => key } };

const none = {
    editProfile: false,
    resendVerification: false,
    markVerified: false,
    sendPasswordReset: false,
    resetTwoFactor: false,
    removePasskey: false,
    unlinkSocialAccount: false,
    revokeSessions: false,
};
const all = Object.fromEntries(
    Object.keys(none).map((key) => [key, true]),
) as typeof none;

beforeEach(() => {
    del.mockClear();
    post.mockClear();
    confirmed.value = true;
});

describe('the account page detail cards (#800)', () => {
    it('shows the security facts and never offers a secret', () => {
        const wrapper = mount(UserSecurityCard, {
            props: {
                userId: 'u1',
                abilities: none,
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
                userId: 'u1',
                abilities: none,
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
                userId: 'u1',
                canEdit: false,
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
                userId: 'u1',
                canUnlink: false,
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

    const security = {
        passwordSet: true,
        twoFactorEnabled: true,
        twoFactorPending: false,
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
        sessions: [],
    };

    it('offers no security operation without the capabilities', () => {
        const wrapper = mount(UserSecurityCard, {
            props: { userId: 'u1', security, abilities: none },
            global,
        });

        expect(wrapper.find('button').exists()).toBe(false);
    });

    it('resets two-factor, removes a passkey and ends sessions only after confirming', async () => {
        const wrapper = mount(UserSecurityCard, {
            props: { userId: 'u1', security, abilities: all },
            global,
        });

        await wrapper.find('[data-test="reset-two-factor"]').trigger('click');
        await wrapper.find('[data-test="remove-passkey"]').trigger('click');
        await wrapper.find('[data-test="end-sessions"]').trigger('click');
        await flushPromises();

        expect(del).toHaveBeenCalledWith('/admin/users/u1/two-factor', {
            preserveScroll: true,
        });
        expect(del).toHaveBeenCalledWith('/admin/users/u1/passkeys/p1', {
            preserveScroll: true,
        });
        expect(del).toHaveBeenCalledWith('/admin/users/u1/sessions', {
            preserveScroll: true,
        });
    });

    it('does nothing when the confirmation is declined', async () => {
        confirmed.value = false;
        const wrapper = mount(UserSecurityCard, {
            props: { userId: 'u1', security, abilities: all },
            global,
        });

        await wrapper.find('[data-test="reset-two-factor"]').trigger('click');
        await flushPromises();

        expect(del).not.toHaveBeenCalled();
    });

    it('unlinks a social account after confirming', async () => {
        const wrapper = mount(UserLinkedAccountsCard, {
            props: {
                userId: 'u1',
                canUnlink: true,
                accounts: [
                    {
                        id: 'a1',
                        provider: 'steam',
                        label: 'Steam',
                        nickname: null,
                        providerUserId: '1',
                        profileUrl: null,
                        linkedAt: '2026-11-01T10:00:00Z',
                    },
                ],
            },
            global,
        });

        await wrapper.find('[data-test="unlink-account"]').trigger('click');
        await flushPromises();

        expect(del).toHaveBeenCalledWith('/admin/users/u1/social-accounts/a1', {
            preserveScroll: true,
        });
    });

    it('shows the edit button only to a holder of the capability', () => {
        const props = {
            userId: 'u1',
            profile: {
                tagline: null,
                statusEmoji: null,
                socialLinks: [],
                profileVisibility: 'public',
                listedInAttendees: false,
                showSeatPublicly: false,
            },
            settings: {
                locale: null,
                timezone: null,
                emailNotifications: true,
                consoleShortcuts: true,
            },
        };

        expect(
            mount(UserSettingsCard, {
                props: { ...props, canEdit: false },
                global,
            })
                .find('[data-test="edit-profile-fields"]')
                .exists(),
        ).toBe(false);
        expect(
            mount(UserSettingsCard, {
                props: { ...props, canEdit: true },
                global,
            })
                .find('[data-test="edit-profile-fields"]')
                .exists(),
        ).toBe(true);
    });

    const user = {
        id: 'u1',
        email: 'erika@example.test',
        verified: false,
    } as Konventix.Identity.Data.UserEditData;

    it('offers the support actions the viewer may run and posts them after confirming', async () => {
        const wrapper = mount(UserAccountActionsCard, {
            props: { user, abilities: all, canMerge: true },
            global,
        });

        await wrapper
            .find('[data-test="resend-verification"]')
            .trigger('click');
        await wrapper.find('[data-test="mark-verified"]').trigger('click');
        await wrapper
            .find('[data-test="send-password-reset"]')
            .trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledWith(
            '/admin/users/u1/verification/resend',
            {},
            { preserveScroll: true },
        );
        expect(post).toHaveBeenCalledWith(
            '/admin/users/u1/verification',
            {},
            { preserveScroll: true },
        );
        expect(post).toHaveBeenCalledWith(
            '/admin/users/u1/password-reset',
            {},
            { preserveScroll: true },
        );
    });

    it('hides the verification actions for a verified address and everything without capabilities', () => {
        const verified = mount(UserAccountActionsCard, {
            props: {
                user: { ...user, verified: true },
                abilities: all,
                canMerge: false,
            },
            global,
        });
        const bare = mount(UserAccountActionsCard, {
            props: { user, abilities: none, canMerge: false },
            global,
        });

        expect(verified.find('[data-test="mark-verified"]').exists()).toBe(
            false,
        );
        expect(
            verified.find('[data-test="send-password-reset"]').exists(),
        ).toBe(true);
        expect(bare.find('button').exists()).toBe(false);
    });
});
