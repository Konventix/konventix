<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import AltchaChallenge from '@/components/auth/AltchaChallenge.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { login } from '@/routes';
import register from '@/routes/register';
import BotGuardFields from '../../../../app-modules/identity/resources/js/components/BotGuardFields.vue';

/**
 * `legalTexts` is every policy version the brand requires agreement to (#350).
 * One checkbox each, never one for all of them — consent under Art. 7(2) GDPR
 * has to be specific. An unticked box posts nothing, which is exactly what the
 * server's `accepted` rule refuses; its message names the text.
 *
 * The label and the link are two elements on purpose: a link inside a `<label>`
 * toggles the box on click. Each box carries `aria-required="true"`, which
 * `ui/checkbox` hands through to its button (#361). The `required` prop stays
 * off: it would also put a native `required` on the hidden input, which blocks
 * the submit with a browser bubble instead of the server's message.
 *
 * The form is `novalidate` for the same reason, and every field is tied to its
 * error through `useFormField` (#180). #229: with native validation on, an
 * empty username got the browser's bubble first — and in a headless run that
 * left nothing on the page at all. Now the empty field reaches the server, and
 * its message is the one error a participant sees, under the field, with focus
 * moved there. The `required` attributes stay: they are what tells assistive
 * technology the field is mandatory.
 */
const props = defineProps<{
    legalTexts: Konventix.Platform.Data.SignupLegalTextData[];
    /** #770: read by `AltchaChallenge`, which shows itself while it is true. */
    altchaRequired?: boolean;
    botGuard: Konventix.Identity.Data.BotGuardData | null;
}>();

defineOptions({
    layout: {
        title: 'Create an account',
        description: 'Enter your details below to create your account',
    },
});

const fields = {
    name: useFormField('name'),
    username: useFormField('username', { hint: true }),
    email: useFormField('email'),
    password: useFormField('password'),
    password_confirmation: useFormField('password_confirmation'),
};

const consentField = (id: string) => useFormField(`consents.${id}`);
</script>

<template>
    <Head :title="$t('Create an account')" />

    <Form
        v-bind="register.store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
        novalidate
        @error="focusFirstInvalid()"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label :for="fields.name.id">{{ $t('Name') }}</Label>
                <Input
                    v-bind="fields.name.inputAttrs(errors.name)"
                    type="text"
                    name="name"
                    required
                    autofocus
                    :tabindex="1"
                    autocomplete="name"
                    :placeholder="$t('Full name')"
                />
                <InputError :id="fields.name.errorId" :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.username.id">{{ $t('Username') }}</Label>
                <Input
                    v-bind="fields.username.inputAttrs(errors.username)"
                    type="text"
                    name="username"
                    required
                    :tabindex="2"
                    autocomplete="username"
                    :placeholder="'ada-lovelace'"
                />
                <p :id="fields.username.hintId" class="text-sm text-text-muted">
                    {{
                        $t(
                            'Your public handle: letters, numbers, hyphens, underscores and dots, starting and ending with a letter or number.',
                        )
                    }}
                </p>
                <InputError
                    :id="fields.username.errorId"
                    :message="errors.username"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.email.id">{{ $t('Email address') }}</Label>
                <Input
                    v-bind="fields.email.inputAttrs(errors.email)"
                    type="email"
                    name="email"
                    required
                    :tabindex="3"
                    autocomplete="email"
                    :placeholder="'email@example.com'"
                />
                <InputError
                    :id="fields.email.errorId"
                    :message="errors.email"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.password.id">{{ $t('Password') }}</Label>
                <PasswordInput
                    v-bind="fields.password.inputAttrs(errors.password)"
                    name="password"
                    required
                    :tabindex="4"
                    autocomplete="new-password"
                    :placeholder="$t('Password')"
                />
                <InputError
                    :id="fields.password.errorId"
                    :message="errors.password"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.password_confirmation.id">{{
                    $t('Confirm password')
                }}</Label>
                <PasswordInput
                    v-bind="
                        fields.password_confirmation.inputAttrs(
                            errors.password_confirmation,
                        )
                    "
                    name="password_confirmation"
                    required
                    :tabindex="5"
                    autocomplete="new-password"
                    :placeholder="$t('Confirm password')"
                />
                <InputError
                    :id="fields.password_confirmation.errorId"
                    :message="errors.password_confirmation"
                />
            </div>

            <fieldset v-if="props.legalTexts.length > 0" class="grid gap-3">
                <legend class="sr-only">{{ $t('Agreements') }}</legend>
                <div
                    v-for="text in props.legalTexts"
                    :key="text.id"
                    class="flex items-start gap-2"
                >
                    <Checkbox
                        v-bind="
                            consentField(text.id).inputAttrs(
                                errors[`consents.${text.id}`],
                            )
                        "
                        :name="`consents[${text.id}]`"
                        aria-required="true"
                        :tabindex="6"
                        class="mt-0.5"
                    />
                    <div class="grid gap-1">
                        <Label :for="consentField(text.id).id">{{
                            $t('I agree to :name', { name: text.name })
                        }}</Label>
                        <TextLink
                            :href="text.url"
                            target="_blank"
                            class="text-sm"
                            :tabindex="6"
                            >{{
                                $t('Read :name', { name: text.name })
                            }}</TextLink
                        >
                        <InputError
                            :id="consentField(text.id).errorId"
                            :message="errors[`consents.${text.id}`]"
                        />
                    </div>
                </div>
            </fieldset>

            <AltchaChallenge purpose="signup" />
            <BotGuardFields
                :guard="props.botGuard"
                :error="errors.signup_guard"
            />

            <Button
                type="submit"
                class="mt-2 w-full"
                :tabindex="7"
                :disabled="processing"
                data-test="register-user-button"
            >
                <Spinner v-if="processing" />
                {{ $t('Create account') }}
            </Button>
        </div>

        <div class="space-x-1 text-center text-sm text-muted-foreground">
            <span>{{ $t('Already have an account?') }}</span>
            <TextLink :href="login()" :tabindex="8">{{
                $t('Log in')
            }}</TextLink>
        </div>
    </Form>
</template>
