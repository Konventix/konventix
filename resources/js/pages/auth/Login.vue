<script setup lang="ts">
import { Form, Head, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import AltchaChallenge from '@/components/auth/AltchaChallenge.vue';
import ConsoleSsoEmergencyAccess from '@/components/auth/ConsoleSsoEmergencyAccess.vue';
import ConsoleSsoSignIn from '@/components/auth/ConsoleSsoSignIn.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { isWebAuthnSupported, requestPasskeyAssertion } from '@/lib/webauthn';
import { ceremonyFailureMessage } from '@/lib/webauthnCodec';
import { register } from '@/routes';
import { create as createDataRequest } from '@/routes/data-requests/public';
import { store } from '@/routes/login';
import passkeyRoutes from '@/routes/passkey';
import { request } from '@/routes/password';
import { redirect as socialRedirect } from '@/routes/social';

defineOptions({
    layout: {
        title: 'Log in to your account',
        description: 'Enter your email and password below to log in',
    },
});

const props = defineProps<{
    status?: string;
    canResetPassword: boolean;
    canRegister: boolean;
    canRequestData?: boolean;
    altchaRequired?: boolean; // #770, read by AltchaChallenge
    /** #533: the providers this brand offers for log-in, already filtered. */
    socialProviders: Konventix.Identity.Data.ProviderOfferData[];
    /** #534: the console's single sign-on; absent off the console host. */
    consoleSso?: Konventix.Identity.Data.ConsoleSsoLoginData | null;
}>();

const fields = {
    email: useFormField('email'),
    password: useFormField('password'),
};

/**
 * The same tick the password form submits, mirrored here so a provider link
 * — a plain navigation, not a form post — carries it too.
 * `SocialAuthController::redirect()` reads it off the query string before
 * handing off to the provider. #533: one link per offered provider; the
 * page names none of them.
 */
const remember = ref(false);

/**
 * Passkeys (bugfix round 2026-09-21, Task 16). The options come from
 * Fortify's `passkey.login-options` as JSON; the assertion goes to
 * `passkey.login` through Inertia, not as JSON, so the server's redirect —
 * the dashboard, or the consent screen when a contract text is outstanding
 * (`ConsentAwarePasskeyLoginResponse`) — is followed like the password
 * form's, and a refusal lands in `errors.credential`. `supported` is read
 * after mount so the SSR markup and the first client render agree.
 */
const page = usePage();
const passkeySupported = ref(false);
const passkeyBusy = ref(false);
const passkeyNotice = ref<string | null>(null);
const passkeyError = computed(
    () => passkeyNotice.value ?? page.props.errors.credential,
);

/**
 * #534: "SSO only" closes every provider button on the console host; what is
 * left (the passkey, behind "Emergency access") decides whether the divider
 * has anything to introduce.
 */
const providersVisible = computed(
    () => props.socialProviders.length > 0 && !props.consoleSso?.ssoOnly,
);
const alternativesVisible = computed(
    () => providersVisible.value || passkeySupported.value,
);

function socialRedirectUrl(provider: string): string {
    return socialRedirect(provider, {
        query: { remember: remember.value ? 1 : 0 },
    }).url;
}

onMounted(() => {
    passkeySupported.value = isWebAuthnSupported();
});

async function signInWithPasskey(): Promise<void> {
    passkeyNotice.value = null;
    passkeyBusy.value = true;

    try {
        const result = await requestPasskeyAssertion(
            passkeyRoutes.loginOptions.url(),
        );

        if (!result.ok) {
            passkeyNotice.value = ceremonyFailureMessage(result.failure);

            return;
        }

        router.post(passkeyRoutes.login.url(), {
            credential: result.credential,
            remember: remember.value,
        });
    } finally {
        passkeyBusy.value = false;
    }
}
</script>

<template>
    <Head :title="$t('Log in')" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-success"
    >
        {{ status }}
    </div>

    <ConsoleSsoSignIn v-if="consoleSso" :sso="consoleSso" class="mb-6" />

    <ConsoleSsoEmergencyAccess :collapsed="consoleSso?.ssoOnly ?? false">
        <Form
            v-bind="store.form()"
            :reset-on-success="['password']"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-6"
            novalidate
            @error="focusFirstInvalid()"
        >
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label :for="fields.email.id">{{
                        $t('Email address')
                    }}</Label>
                    <Input
                        v-bind="fields.email.inputAttrs(errors.email)"
                        type="email"
                        name="email"
                        required
                        autofocus
                        :tabindex="1"
                        autocomplete="email"
                        :placeholder="'email@example.com'"
                    />
                    <InputError
                        :id="fields.email.errorId"
                        :message="errors.email"
                    />
                </div>

                <div class="grid gap-2">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <Label :for="fields.password.id">{{
                            $t('Password')
                        }}</Label>
                        <TextLink
                            v-if="canResetPassword"
                            :href="request()"
                            class="text-sm"
                            :tabindex="5"
                        >
                            {{ $t('Forgot your password?') }}
                        </TextLink>
                    </div>
                    <PasswordInput
                        v-bind="fields.password.inputAttrs(errors.password)"
                        name="password"
                        required
                        :tabindex="2"
                        autocomplete="current-password"
                        :placeholder="$t('Password')"
                    />
                    <InputError
                        :id="fields.password.errorId"
                        :message="errors.password"
                    />
                </div>

                <div class="flex items-center justify-between">
                    <Label for="remember" class="flex items-center space-x-3">
                        <Checkbox
                            id="remember"
                            v-model="remember"
                            name="remember"
                            :tabindex="3"
                        />
                        <span>{{ $t('Remember me') }}</span>
                    </Label>
                </div>

                <AltchaChallenge purpose="login" />

                <Button
                    type="submit"
                    class="mt-4 w-full"
                    :tabindex="4"
                    :disabled="processing"
                    data-test="login-button"
                >
                    <Spinner v-if="processing" />
                    {{ $t('Log in') }}
                </Button>
            </div>

            <div
                v-if="canRegister"
                class="space-x-1 text-center text-sm text-muted-foreground"
            >
                <span>{{ $t("Don't have an account?") }}</span>
                <TextLink :href="register()" :tabindex="6">{{
                    $t('Create an account')
                }}</TextLink>
            </div>

            <div
                v-if="canRequestData"
                class="space-x-1 text-center text-sm text-muted-foreground"
            >
                <span>{{ $t('No account, or no access to it?') }}</span>
                <TextLink :href="createDataRequest()">{{
                    $t('Request your data')
                }}</TextLink>
            </div>
        </Form>

        <div v-if="alternativesVisible" class="relative my-6">
            <div class="absolute inset-0 flex items-center">
                <span class="w-full border-t border-border" />
            </div>
            <div class="relative flex justify-center text-xs uppercase">
                <span class="bg-background px-2 text-muted-foreground">
                    {{ $t('Or continue with') }}
                </span>
            </div>
        </div>

        <div v-if="alternativesVisible" class="flex flex-col gap-3">
            <template v-if="!consoleSso?.ssoOnly">
                <Button
                    v-for="(provider, index) in socialProviders"
                    :key="provider.provider"
                    as-child
                    variant="outline"
                    class="w-full"
                    :tabindex="7 + index"
                >
                    <!--
                        A plain navigation, not a Form: the provider round trip starts
                        with a redirect, not a POST, and `SocialAuthController::redirect()`
                        reads the "remember" tick straight off this link's query string.
                    -->
                    <a :href="socialRedirectUrl(provider.provider)">{{
                        $t('Sign in with :provider', {
                            provider: provider.label,
                        })
                    }}</a>
                </Button>
            </template>

            <Button
                v-if="passkeySupported"
                type="button"
                variant="outline"
                class="w-full"
                :tabindex="7 + (providersVisible ? socialProviders.length : 0)"
                :disabled="passkeyBusy"
                data-test="passkey-login-button"
                @click="signInWithPasskey"
            >
                <Spinner v-if="passkeyBusy" />
                {{ $t('Sign in with a passkey') }}
            </Button>

            <p
                v-if="passkeyError"
                class="text-center text-sm text-danger"
                role="alert"
                data-test="passkey-login-error"
            >
                {{ passkeyError }}
            </p>
        </div>
    </ConsoleSsoEmergencyAccess>
</template>
