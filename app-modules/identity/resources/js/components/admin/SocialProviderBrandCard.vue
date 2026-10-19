<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/brands/sign-in';
import { resolveOverride, turnsOff } from '../../lib/overrides';
import SocialProviderLockOutConfirm from './SocialProviderLockOutConfirm.vue';
import TriStateSwitch from './TriStateSwitch.vue';

/**
 * A brand's sign-in switches over the operator's (#533, ADR-0082) — a card
 * on the brand edit page, contributed through `BrandSettingsCard` and shown
 * only to a viewer who may save it. Credentials are the operator's and are
 * not here. Its own form and its own ADR-0038 dirty guard.
 */
type Provider = Konventix.Identity.Data.BrandSocialProviderCardData;
type Switch = Konventix.Identity.Data.SocialSwitchData;
type Action = Konventix.Identity.Enums.SocialAction;

const props = defineProps<{ brandId: string; providers: Provider[] }>();

function switchOf(provider: Provider, action: Action): Switch {
    return provider.switches.find((entry) => entry.action === action) as Switch;
}

const form = useForm({
    overrides: props.providers.map((provider) => ({
        provider: provider.provider,
        signup: switchOf(provider, 'signup').stored,
        login: switchOf(provider, 'login').stored,
        link: switchOf(provider, 'link').stored,
    })),
});

useUnsavedChanges(() => form.isDirty);

function inheritLabel(provider: Provider, action: Action): string {
    return switchOf(provider, action).inherited
        ? trans('Like the operator (on)')
        : trans('Like the operator (off)');
}

/** Rule 1, per provider: sign-up waits while log-in is off here. */
function loginOn(index: number): boolean {
    const provider = props.providers[index];

    return (
        provider.available &&
        resolveOverride(
            form.overrides[index].login,
            switchOf(provider, 'login').inherited,
        )
    );
}

type LockOut = InstanceType<typeof SocialProviderLockOutConfirm>;

const lockOuts = new Map<string, LockOut>();

/** One lock-out note per provider, found again by the provider's key. */
function trackLockOut(key: string, instance: unknown): void {
    if (instance) {
        lockOuts.set(key, instance as LockOut);
    } else {
        lockOuts.delete(key);
    }
}

/** Why sign-up is disabled: the provider is not set up, or log-in is off (C8). */
function signupHint(provider: Provider, index: number): string | undefined {
    if (!provider.available) {
        return trans('The operator has not set this provider up yet.');
    }

    return loginOn(index) ? undefined : trans('Sign-up needs log-in.');
}

/**
 * The form always posts all three switches of every provider: the Action
 * writes them as given, so an omitted one would reset to "inherit".
 */
async function submit(): Promise<void> {
    for (const [index, provider] of props.providers.entries()) {
        const login = switchOf(provider, 'login');

        // The lock-out warning (#533): only when this save turns log-in off.
        if (
            turnsOff(
                login.stored,
                login.inherited,
                form.overrides[index].login,
            ) &&
            !((await lockOuts.get(provider.provider)?.confirmTurnOff()) ?? true)
        ) {
            return;
        }
    }

    form.put(update(props.brandId).url, {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Sign-in with Steam and Discord') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form
                class="flex flex-col gap-6"
                novalidate
                @submit.prevent="submit"
            >
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Which providers people may use on this brand. “Like the operator” follows the Sign-in providers page.',
                        )
                    }}
                </p>

                <fieldset
                    v-for="(provider, index) in providers"
                    :key="provider.provider"
                    class="grid gap-3"
                >
                    <legend
                        class="flex items-center gap-2 font-medium text-text"
                    >
                        {{ provider.label }}
                        <Badge v-if="!provider.available" variant="destructive">
                            {{ $t('Unavailable') }}
                        </Badge>
                    </legend>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <TriStateSwitch
                            :id="`brand-social-${provider.provider}-signup`"
                            v-model="form.overrides[index].signup"
                            :label="$t('Sign up')"
                            :inherit-label="inheritLabel(provider, 'signup')"
                            :disabled="!loginOn(index)"
                            :hint="signupHint(provider, index)"
                        />
                        <TriStateSwitch
                            :id="`brand-social-${provider.provider}-login`"
                            v-model="form.overrides[index].login"
                            :label="$t('Log in')"
                            :inherit-label="inheritLabel(provider, 'login')"
                        />
                        <TriStateSwitch
                            :id="`brand-social-${provider.provider}-link`"
                            v-model="form.overrides[index].link"
                            :label="$t('Link accounts')"
                            :inherit-label="inheritLabel(provider, 'link')"
                        />
                    </div>
                    <SocialProviderLockOutConfirm
                        :ref="(el) => trackLockOut(provider.provider, el)"
                        :provider-label="provider.label"
                        :count="provider.providerOnlyAccounts"
                    />
                </fieldset>

                <InputError :message="form.errors.overrides" />

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing"
                    >
                        {{ $t('Save sign-in settings') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
