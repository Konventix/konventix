<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/settings/sign-in';
import {
    blankToNull,
    exceedsLimit,
    resolveOverride,
    turnsOff,
} from '../../lib/overrides';
import CredentialField from './CredentialField.vue';
import SocialProviderLockOutConfirm from './SocialProviderLockOutConfirm.vue';
import TriStateSwitch from './TriStateSwitch.vue';

/**
 * One provider on the console's Sign-in providers page (#533, ADR-0082): its
 * availability, the three switches the operator sets for every brand
 * (brands may override them on their own page), its write-only credentials,
 * and the callback URLs to register at the provider. Its own form and its
 * own ADR-0038 dirty guard, like every card on a console page.
 */
type CardData = Konventix.Identity.Data.SocialProviderSettingsCardData;
type Switch = Konventix.Identity.Data.SocialSwitchData;
type Action = Konventix.Identity.Enums.SocialAction;

const props = defineProps<{ card: CardData }>();

function switchOf(action: Action): Switch {
    return props.card.switches.find(
        (entry) => entry.action === action,
    ) as Switch;
}

const form = useForm({
    signup: switchOf('signup').stored,
    login: switchOf('login').stored,
    link: switchOf('link').stored,
    credentials: { client_id: '', client_secret: '', api_key: '' } as Record<
        string,
        string
    >,
    clear: { client_id: false, client_secret: false, api_key: false } as Record<
        string,
        boolean
    >,
});

useUnsavedChanges(() => form.isDirty);

/** Rule 1: sign-up needs log-in, so its switch waits while log-in is off. */
const loginOn = computed(
    () =>
        props.card.available &&
        resolveOverride(form.login, switchOf('login').inherited),
);

/** Why sign-up is disabled: no credentials, or log-in is off (C8). */
const signupHint = computed(() => {
    if (!props.card.available) {
        return trans('Offered nowhere until these are set: :fields.', {
            fields: missingText.value,
        });
    }

    return loginOn.value ? undefined : trans('Sign-up needs log-in.');
});

function inheritLabel(action: Action): string {
    return switchOf(action).inherited
        ? trans('Default (configuration: on)')
        : trans('Default (configuration: off)');
}

const fieldLabels = computed<Record<string, string>>(() => ({
    client_id: trans('Client ID'),
    client_secret: trans('Client secret'),
    api_key: trans('Web API key'),
}));

/** The Data class's field names, where the server files a field's error. */
const errorKeys: Record<string, string> = {
    client_id: 'clientId',
    client_secret: 'clientSecret',
    api_key: 'apiKey',
};

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const missingText = computed(() =>
    props.card.missingCredentials
        .map((field) => fieldLabels.value[field] ?? field)
        .join(', '),
);

const tooManyCallbacks = computed(() =>
    exceedsLimit(props.card.callbackUrls, props.card.callbackUrlLimit),
);

const lockOut = ref<InstanceType<typeof SocialProviderLockOutConfirm>>();

/**
 * The form always posts all three switches: the Action writes them as given,
 * so an omitted one would reset to "inherit".
 */
async function submit(): Promise<void> {
    const login = switchOf('login');

    // The lock-out warning (#533): when this save turns log-in off, or removes
    // a stored credential the provider needs (it becomes unavailable, which
    // switches log-in off in effect; the environment may still cover it, the
    // warning then errs on the careful side).
    const removesCredential = props.card.credentials.some(
        (field) => form.clear[field.field] && field.source === 'database',
    );

    if (
        (turnsOff(login.stored, login.inherited, form.login) ||
            (removesCredential && loginOn.value)) &&
        !((await lockOut.value?.confirmTurnOff()) ?? true)
    ) {
        return;
    }

    form.transform((data) => ({
        signup: data.signup,
        login: data.login,
        link: data.link,
        clientId: blankToNull(data.credentials.client_id),
        clientSecret: blankToNull(data.credentials.client_secret),
        apiKey: blankToNull(data.credentials.api_key),
        clearClientId: data.clear.client_id,
        clearClientSecret: data.clear.client_secret,
        clearApiKey: data.clear.api_key,
    })).put(update(props.card.provider).url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('credentials', 'clear');
            form.defaults();
        },
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle class="flex flex-wrap items-center gap-2">
                {{ card.label }}
                <Badge
                    :variant="card.available ? 'default' : 'destructive'"
                    data-test="availability"
                >
                    {{ card.available ? $t('Available') : $t('Unavailable') }}
                </Badge>
            </CardTitle>
        </CardHeader>
        <CardContent>
            <form
                class="flex flex-col gap-6"
                novalidate
                @submit.prevent="submit"
            >
                <p
                    v-if="!card.available"
                    class="text-sm text-danger"
                    data-test="unavailable-reason"
                >
                    {{
                        $t('Offered nowhere until these are set: :fields.', {
                            fields: missingText,
                        })
                    }}
                </p>

                <div class="grid gap-3 sm:grid-cols-3">
                    <TriStateSwitch
                        :id="`social-${card.provider}-signup`"
                        v-model="form.signup"
                        :label="$t('Sign up')"
                        :inherit-label="inheritLabel('signup')"
                        :disabled="!loginOn"
                        :hint="signupHint"
                    />
                    <TriStateSwitch
                        :id="`social-${card.provider}-login`"
                        v-model="form.login"
                        :label="$t('Log in')"
                        :inherit-label="inheritLabel('login')"
                    />
                    <TriStateSwitch
                        :id="`social-${card.provider}-link`"
                        v-model="form.link"
                        :label="$t('Link accounts')"
                        :inherit-label="inheritLabel('link')"
                    />
                </div>

                <SocialProviderLockOutConfirm
                    ref="lockOut"
                    :provider-label="card.label"
                    :count="card.providerOnlyAccounts"
                />

                <div
                    v-if="card.credentials.length > 0"
                    class="grid gap-4 sm:grid-cols-2"
                >
                    <CredentialField
                        v-for="field in card.credentials"
                        :id="`social-${card.provider}-${field.field}`"
                        :key="field.field"
                        v-model="form.credentials[field.field]"
                        v-model:clear="form.clear[field.field]"
                        :label="fieldLabels[field.field] ?? field.field"
                        :secret="field.secret"
                        :source="field.source"
                        :error="errors[errorKeys[field.field]]"
                    />
                </div>

                <div v-if="card.callbackUrls.length > 0" class="grid gap-2">
                    <p class="text-sm font-medium text-text">
                        {{
                            $t('Callback URLs to register at :provider', {
                                provider: card.label,
                            })
                        }}
                    </p>
                    <ul class="grid gap-1 text-sm" data-test="callback-urls">
                        <li v-for="url in card.callbackUrls" :key="url">
                            <code class="break-all select-all">{{ url }}</code>
                        </li>
                    </ul>
                    <p
                        v-if="tooManyCallbacks"
                        class="text-sm text-warning"
                        data-test="callback-limit"
                    >
                        {{
                            $t(
                                ':provider accepts at most :limit callback URLs; this instance has :count. Register the hosts people actually sign in on.',
                                {
                                    provider: card.label,
                                    limit: String(card.callbackUrlLimit),
                                    count: String(card.callbackUrls.length),
                                },
                            )
                        }}
                    </p>
                </div>

                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save') }}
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
