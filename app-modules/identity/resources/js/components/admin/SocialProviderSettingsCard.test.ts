// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const submitted: { url: string; data: Record<string, unknown> }[] = [];
const confirm = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        let transformer = (data: Record<string, unknown>) => data;
        const form = reactive({
            ...structuredClone(initial),
            errors: {},
            processing: false,
            isDirty: false,
            reset: vi.fn(),
            defaults: vi.fn(),
            transform(
                callback: (
                    data: Record<string, unknown>,
                ) => Record<string, unknown>,
            ) {
                transformer = callback;

                return form;
            },
            put(url: string) {
                const data = Object.fromEntries(
                    Object.keys(initial).map((key) => [
                        key,
                        (form as Record<string, unknown>)[key],
                    ]),
                );
                submitted.push({ url, data: transformer(data) });
            },
        });

        return form;
    },
}));
vi.mock('@/routes/admin/settings/sign-in', () => ({
    update: (provider: string) => ({
        url: `/admin/settings/sign-in/${provider}`,
    }),
}));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => confirm }));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: vi.fn(),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
    transChoice: (key: string) => key,
}));

import { selectOption, silenceSsrContextWarning } from '../../testing/support';
import CredentialField from './CredentialField.vue';
import SocialProviderSettingsCard from './SocialProviderSettingsCard.vue';

silenceSsrContextWarning();

type Card = Konventix.Identity.Data.SocialProviderSettingsCardData;

function card(overrides: Partial<Card> = {}): Card {
    return {
        provider: 'discord',
        label: 'Discord',
        available: true,
        missingCredentials: [],
        credentials: [
            { field: 'client_id', secret: false, source: 'database' },
            { field: 'client_secret', secret: true, source: 'database' },
        ],
        switches: [
            {
                action: 'signup',
                stored: null,
                inherited: true,
                effective: true,
                source: 'config',
            },
            {
                action: 'login',
                stored: null,
                inherited: true,
                effective: true,
                source: 'config',
            },
            {
                action: 'link',
                stored: null,
                inherited: true,
                effective: true,
                source: 'config',
            },
        ],
        providerOnlyAccounts: 0,
        callbackUrls: ['https://sx31.example/auth/discord/callback'],
        callbackUrlLimit: 10,
        ...overrides,
    } as Card;
}

const mountCard = (props: Partial<Card> = {}) =>
    mount(SocialProviderSettingsCard, {
        props: { card: card(props) },
        global: {
            mocks: { $t: (key: string) => key },
        },
    });

/**
 * #533: one provider's card on the console's sign-in page.
 */
describe('SocialProviderSettingsCard', () => {
    beforeEach(() => {
        submitted.length = 0;
        confirm.mockReset();
    });

    it('disables sign-up while log-in is effectively off', () => {
        const wrapper = mountCard({
            switches: [
                {
                    action: 'signup',
                    stored: null,
                    inherited: true,
                    effective: false,
                    source: 'config',
                },
                {
                    action: 'login',
                    stored: false,
                    inherited: true,
                    effective: false,
                    source: 'operator',
                },
                {
                    action: 'link',
                    stored: null,
                    inherited: true,
                    effective: true,
                    source: 'config',
                },
            ] as Card['switches'],
        });

        expect(
            wrapper.find('#social-discord-signup').attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper.find('#social-discord-login').attributes('disabled'),
        ).toBeUndefined();
    });

    it('asks before turning log-in off for accounts that have no other way in, and saves nothing on cancel', async () => {
        const wrapper = mountCard({ providerOnlyAccounts: 3 });
        await selectOption(wrapper.find('#social-discord-login'), 2);

        confirm.mockResolvedValueOnce(false);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(confirm).toHaveBeenCalledTimes(1);
        expect(submitted).toHaveLength(0);

        confirm.mockResolvedValueOnce(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(submitted).toHaveLength(1);
        expect(submitted[0].url).toBe('/admin/settings/sign-in/discord');
        expect(submitted[0].data.login).toBe(false);
    });

    it('asks before removing a stored credential that accounts depend on', async () => {
        const wrapper = mountCard({ providerOnlyAccounts: 2 });
        await wrapper
            .findAllComponents(CredentialField)[1]
            .vm.$emit('update:clear', true);

        confirm.mockResolvedValueOnce(false);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(confirm).toHaveBeenCalledTimes(1);
        expect(submitted).toHaveLength(0);

        confirm.mockResolvedValueOnce(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(submitted).toHaveLength(1);
    });

    it('does not ask about a removal when nobody depends on the provider', async () => {
        const wrapper = mountCard({ providerOnlyAccounts: 0 });
        await wrapper
            .findAllComponents(CredentialField)[1]
            .vm.$emit('update:clear', true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(confirm).not.toHaveBeenCalled();
        expect(submitted).toHaveLength(1);
    });

    it('does not ask when nobody depends on the provider', async () => {
        const wrapper = mountCard({ providerOnlyAccounts: 0 });
        await selectOption(wrapper.find('#social-discord-login'), 2);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(confirm).not.toHaveBeenCalled();
        expect(submitted).toHaveLength(1);
    });

    it('sends blank credential fields as null and Remove as a clear flag', async () => {
        const wrapper = mountCard();
        const fields = wrapper.findAllComponents(CredentialField);
        await fields[1].vm.$emit('update:clear', true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(submitted[0].data).toMatchObject({
            clientId: null,
            clientSecret: null,
            apiKey: null,
            clearClientId: false,
            clearClientSecret: true,
            clearApiKey: false,
        });
    });

    it('always posts all three switches, so none resets to inherit', async () => {
        const wrapper = mountCard();
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(submitted[0].data).toHaveProperty('signup', null);
        expect(submitted[0].data).toHaveProperty('login', null);
        expect(submitted[0].data).toHaveProperty('link', null);
    });

    it('names the missing credentials on a disabled sign-up when the provider is unavailable', () => {
        const wrapper = mountCard({
            available: false,
            missingCredentials: ['client_id'],
        });

        expect(wrapper.find('#social-discord-signup-hint').text()).toContain(
            'Offered nowhere until these are set',
        );
    });

    it('says why an unavailable provider is offered nowhere', () => {
        const wrapper = mountCard({
            available: false,
            missingCredentials: ['client_id', 'client_secret'],
        });

        expect(wrapper.find('[data-test="unavailable-reason"]').exists()).toBe(
            true,
        );
    });

    it('warns when more callback URLs exist than the provider accepts', () => {
        const urls = Array.from(
            { length: 11 },
            (_, index) => `https://b${index}.example/auth/discord/callback`,
        );

        expect(
            mountCard({ callbackUrls: urls })
                .find('[data-test="callback-limit"]')
                .exists(),
        ).toBe(true);
        expect(mountCard().find('[data-test="callback-limit"]').exists()).toBe(
            false,
        );
    });
});
