// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const submitted: { url: string; data: Record<string, unknown> }[] = [];
const confirm = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        const form = reactive({
            ...structuredClone(initial),
            errors: {},
            processing: false,
            isDirty: false,
            defaults: vi.fn(),
            put(url: string) {
                // JSON, not structuredClone: the rows are reactive proxies.
                submitted.push({
                    url,
                    data: JSON.parse(
                        JSON.stringify({
                            overrides: (form as Record<string, unknown>)
                                .overrides,
                        }),
                    ),
                });
            },
        });

        return form;
    },
}));
vi.mock('@/routes/admin/brands/sign-in', () => ({
    update: (brand: string) => ({ url: `/admin/brands/${brand}/sign-in` }),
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
import SocialProviderBrandCard from './SocialProviderBrandCard.vue';

silenceSsrContextWarning();

type Provider = Konventix.Identity.Data.BrandSocialProviderCardData;

function provider(key: string, providerOnlyAccounts = 0): Provider {
    return {
        provider: key,
        label: key === 'steam' ? 'Steam' : 'Discord',
        available: true,
        providerOnlyAccounts,
        switches: [
            {
                action: 'signup',
                stored: null,
                inherited: true,
                effective: true,
                source: 'operator',
            },
            {
                action: 'login',
                stored: null,
                inherited: true,
                effective: true,
                source: 'operator',
            },
            {
                action: 'link',
                stored: null,
                inherited: true,
                effective: true,
                source: 'operator',
            },
        ],
    } as Provider;
}

const mountCard = (providers: Provider[]) =>
    mount(SocialProviderBrandCard, {
        props: { brandId: 'brand-1', providers },
        global: {
            mocks: { $t: (key: string) => key },
        },
    });

/**
 * #533: a brand's override card — three tri-states per provider, the same
 * lock-out question as the operator page, one save for all providers.
 */
describe('SocialProviderBrandCard', () => {
    beforeEach(() => {
        submitted.length = 0;
        confirm.mockReset();
    });

    it('words the inherited state as the operator’s', () => {
        expect(
            mountCard([provider('steam')])
                .find('#brand-social-steam-login')
                .findAll('option')[0]
                .text(),
        ).toBe('Like the operator (on)');
    });

    it('asks before a brand override turns log-in off for people without another way in', async () => {
        const wrapper = mountCard([provider('steam', 2), provider('discord')]);
        await selectOption(wrapper.find('#brand-social-steam-login'), 2);

        confirm.mockResolvedValueOnce(false);
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(submitted).toHaveLength(0);

        confirm.mockResolvedValueOnce(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(submitted[0].url).toBe('/admin/brands/brand-1/sign-in');
        expect(submitted[0].data.overrides).toEqual([
            { provider: 'steam', signup: null, login: false, link: null },
            { provider: 'discord', signup: null, login: null, link: null },
        ]);
    });

    it('disables sign-up where log-in is off for the brand', async () => {
        const wrapper = mountCard([provider('steam')]);
        await selectOption(wrapper.find('#brand-social-steam-login'), 2);

        expect(
            wrapper.find('#brand-social-steam-signup').attributes('disabled'),
        ).toBeDefined();
        expect(wrapper.text()).toContain('Sign-up needs log-in.');
    });

    it('names the provider as the reason when it is not set up, not "needs log-in"', () => {
        const unavailable = { ...provider('discord'), available: false };
        const wrapper = mountCard([unavailable]);

        expect(
            wrapper.find('#brand-social-discord-signup').attributes('disabled'),
        ).toBeDefined();
        expect(wrapper.text()).toContain(
            'The operator has not set this provider up yet.',
        );
        expect(wrapper.text()).not.toContain('Sign-up needs log-in.');
    });

    it('posts all three switches of every provider, also when nothing changed', async () => {
        const wrapper = mountCard([provider('steam'), provider('discord')]);

        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(confirm).not.toHaveBeenCalled();
        expect(submitted[0].data.overrides).toEqual([
            { provider: 'steam', signup: null, login: null, link: null },
            { provider: 'discord', signup: null, login: null, link: null },
        ]);
    });
});
